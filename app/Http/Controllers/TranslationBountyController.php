<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreComicRequest;
use App\Models\BountySubmission;
use App\Models\Comic;
use App\Models\Page;
use App\Models\TranslationBounty;
use App\Models\User;
use App\Notifications\SocialNotification;
use App\Services\BountyExpiration;
use App\Services\BountyPayments;
use App\Services\BountySourcePreview;
use App\Services\CashWallet;
use App\Support\ImageStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class TranslationBountyController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'status' => 'nullable|in:open,approved,expired,cancelled',
            'language' => 'nullable|string|max:40',
        ]);
        $bounties = TranslationBounty::query()
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['language'] ?? null, fn ($query, $language) => $query->where('target_language', $language))
            ->latest()->paginate(20)->withQueryString();

        return view('bounties.index', compact('bounties'));
    }

    public function show(Request $request, TranslationBounty $bounty, BountyPayments $payments, CashWallet $cash, BountyExpiration $expiration): View
    {
        $expiration->refreshCashBounty($bounty);
        $user = $request->user();
        $submissions = $user ? $bounty->submissions()->where('user_id', $user->id)->latest()->get() : collect();
        $winner = $bounty->winner_id ? User::query()->find($bounty->winner_id) : null;

        return view('bounties.show', compact('bounty', 'submissions', 'winner') + [
            'balance' => $user ? max(0, (int) $user->experience + (int) $user->bounty_point_adjustment) : 0,
            'cashAvailable' => $bounty->payment_gateway !== null && $payments->gateway()?->identifier() === $bounty->payment_gateway,
            'walletBalance' => $cash->availableForBounty($user, $bounty),
        ]);
    }

    public function mine(Request $request): View
    {
        $user = $request->user();

        return view('bounties.mine', [
            'bounties' => TranslationBounty::query()->where('user_id', $user->id)->latest()->paginate(15, pageName: 'pedidos'),
            'contributions' => DB::table('bounty_contributions')->join('translation_bounties', 'translation_bounties.id', '=', 'bounty_contributions.translation_bounty_id')
                ->where('bounty_contributions.user_id', $user->id)
                ->select('bounty_contributions.*', 'translation_bounties.title')
                ->latest('bounty_contributions.id')->paginate(15, pageName: 'apoios'),
            'submissions' => BountySubmission::query()->with('bounty')->where('user_id', $user->id)->latest()->paginate(15, pageName: 'traducoes'),
            'cashContributions' => DB::table('bounty_payments')->join('translation_bounties', 'translation_bounties.id', '=', 'bounty_payments.translation_bounty_id')
                ->where('bounty_payments.user_id', $user->id)
                ->select('bounty_payments.*', 'translation_bounties.title', 'translation_bounties.status as bounty_status', 'translation_bounties.deadline')
                ->latest('bounty_payments.created_at')->paginate(15, pageName: 'aportes'),
        ]);
    }

    public function create(CashWallet $cash): View
    {
        return view('bounties.form', [
            'bounty' => new TranslationBounty,
            'quoteGateways' => $cash->quoteGateways(),
            'defaultGateway' => $cash->enrollmentGateway(),
        ]);
    }

    public function edit(Request $request, TranslationBounty $bounty): View
    {
        abort_unless($bounty->user_id === $request->user()->id && $bounty->acceptsSubmissions(), 403);

        $lockedTerms = $this->termsLocked($bounty);

        return view('bounties.form', compact('bounty', 'lockedTerms'));
    }

    public function save(Request $request, BountySourcePreview $preview, CashWallet $cash, ?TranslationBounty $bounty = null): RedirectResponse
    {
        if ($bounty?->exists) {
            abort_unless($bounty->user_id === $request->user()->id, 403);
        }
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'source' => 'required|in:ehentai,other',
            'source_url' => 'required|url:http,https|max:2000',
            'source_language' => 'required|string|max:40',
            'target_language' => 'required|string|max:40|different:source_language',
            'scope' => 'required|string|max:5000',
            'tags' => 'nullable|string|max:1500',
            'deadline' => 'required|date|after:now',
            'thumbnail' => 'nullable|image|mimes:jpeg,png,gif,webp|max:5120',
            'thumbnail_action' => 'nullable|in:keep,remove,preview',
            'thumbnail_token' => 'nullable|string|max:130',
            'reward_type' => 'nullable|in:points,cash',
            'wallet_gateway' => 'nullable|string|max:100',
        ]);
        $rewardType = $bounty?->exists ? $bounty->reward_type : ($data['reward_type'] ?? 'points');
        $gateway = $bounty?->exists ? $bounty->payment_gateway : ($rewardType === 'cash' ? $cash->enrollmentGateway($data['wallet_gateway'] ?? null) : null);
        abort_if($rewardType !== 'points' && ! $gateway, 503, 'O provedor da recompensa ainda não está disponível.');
        unset($data['reward_type'], $data['wallet_gateway']);
        abort_unless($preview->isReference($data['source_url']), 422, 'Informe um link público sem credenciais.');
        $path = null;
        $replacement = null;
        try {
            $saved = DB::transaction(function () use ($request, $bounty, $data, $preview, $rewardType, $gateway, &$path, &$replacement): TranslationBounty {
                $saved = $bounty?->exists ? TranslationBounty::query()->lockForUpdate()->findOrFail($bounty->id) : new TranslationBounty;
                if ($saved->exists) {
                    abort_unless($saved->acceptsSubmissions(), 409, 'O prazo de edição terminou.');
                    if ($this->termsLocked($saved)) {
                        $data = array_diff_key($data, array_flip(['source', 'source_url', 'source_language', 'target_language', 'scope', 'deadline']));
                    }
                }
                $replacement = $saved->thumbnail;
                $fields = array_diff_key($data, array_flip(['thumbnail', 'thumbnail_action', 'thumbnail_token']));
                $linkChanged = isset($fields['source_url']) && $fields['source_url'] !== $saved->source_url;
                $action = $data['thumbnail_action'] ?? 'keep';
                $path = $request->hasFile('thumbnail')
                    ? ImageStore::put($request->file('thumbnail'), 'bounty-thumbnails')
                    : ($action === 'preview' ? $preview->saveThumbnail($data['thumbnail_token'] ?? '', $fields['source_url'] ?? $saved->source_url) : null);
                $saved->fill($fields);
                $saved->thumbnail = $path ?? (($action === 'remove' || $linkChanged) ? null : $replacement);
                if (! $saved->exists) {
                    $saved->user_id = $request->user()->id;
                    $saved->reward_type = $rewardType;
                    $saved->payment_gateway = $gateway;
                }
                $saved->save();

                return $saved;
            });
        } catch (Throwable $exception) {
            ImageStore::delete($path);
            throw $exception;
        }
        if ($replacement !== $saved->thumbnail) {
            ImageStore::delete($replacement);
        }

        return redirect()->route('bounties.show', $saved)->with('success', 'Pedido salvo.');
    }

    public function preview(Request $request, BountySourcePreview $preview): JsonResponse
    {
        $data = $request->validate(['source' => 'required|in:ehentai,other', 'source_url' => 'required|url:http,https|max:2000']);

        return response()->json($preview->lookup($data['source'], $data['source_url']));
    }

    public function contribute(Request $request, TranslationBounty $bounty): RedirectResponse
    {
        $data = $request->validate(['points' => 'required|integer|min:1|max:100000', 'attempt' => 'required|uuid']);
        DB::transaction(function () use ($request, $bounty, $data): void {
            $locked = TranslationBounty::query()->lockForUpdate()->findOrFail($bounty->id);
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $previous = DB::table('bounty_contributions')->where('attempt', $data['attempt'])->first();
            if ($previous) {
                abort_unless((int) $previous->translation_bounty_id === $locked->id && (int) $previous->user_id === $user->id
                    && (int) $previous->points === (int) $data['points'], 409);

                return;
            }
            abort_unless($locked->acceptsSubmissions(), 409, 'O prazo de contribuição terminou.');
            abort_if($locked->isCashReward() || $locked->usesWallet(), 409, 'Este bounty não aceita pontos.');
            abort_if($user->id === $locked->user_id, 403, 'Você não pode contribuir para seu próprio pedido.');
            abort_if((int) $user->experience + (int) $user->bounty_point_adjustment < (int) $data['points'], 422, 'Saldo insuficiente de pontos.');
            DB::table('bounty_contributions')->insert([
                'translation_bounty_id' => $locked->id, 'user_id' => $user->id,
                'attempt' => $data['attempt'], 'points' => $data['points'], 'created_at' => now(), 'updated_at' => now(),
            ]);
            $user->decrement('bounty_point_adjustment', $data['points']);
            $locked->increment('reward_points', $data['points']);
        }, 3);

        return back()->with('success', 'Contribuição reservada.');
    }

    public function upload(TranslationBounty $bounty): View
    {
        abort_unless($bounty->acceptsSubmissions(), 409);

        return view('comics.upload', ['bounty' => $bounty, 'scheduledDateCounts' => []]);
    }

    public function submit(StoreComicRequest $request, TranslationBounty $bounty): JsonResponse
    {
        $data = $request->validate([
            'author' => 'nullable|string|max:255', 'desc' => 'nullable|string|max:10000',
            'tags' => 'nullable|string|max:1500', 'expected_pages' => 'required|integer|min:1|max:1000',
        ]);
        $files = array_values($request->file('folder') ?? $request->file('images') ?? []);
        abort_unless(count($files) === 1, 422);
        $path = $this->stage($files[0]);
        try {
            $submission = DB::transaction(function () use ($request, $bounty, $data, $path): BountySubmission {
                $locked = TranslationBounty::query()->lockForUpdate()->findOrFail($bounty->id);
                abort_unless($locked->acceptsSubmissions(), 409);

                return $locked->submissions()->create([
                    'user_id' => $request->user()->id, 'title' => $request->validated('title'),
                    'author' => $data['author'] ?? null, 'description' => $data['desc'] ?? null, 'tags' => $data['tags'] ?? null,
                    'expected_pages' => $data['expected_pages'], 'pages' => [$path],
                ]);
            }, 3);
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }

        return response()->json([
            'comic_id' => $submission->id,
            'page_url' => route('bounties.submissions.append', $submission),
            'finish_url' => route('bounties.submissions.finish', $submission),
            'redirect' => route('bounties.submissions.show', $submission),
        ]);
    }

    public function append(Request $request, BountySubmission $submission): JsonResponse
    {
        abort_unless($submission->user_id === $request->user()->id, 403);
        $data = $request->validate([
            'image' => 'required|file|mimes:jpeg,png,jpg,gif,webp|max:'.(config('upload.max_file_mb', 10) * 1024),
            'position' => 'required|integer|min:2|max:1000',
        ]);
        $path = null;
        try {
            DB::transaction(function () use ($submission, $data, &$path): void {
                $locked = BountySubmission::query()->lockForUpdate()->findOrFail($submission->id);
                abort_unless($locked->status === 'draft' && $data['position'] <= $locked->expected_pages, 409);
                $pages = $locked->pages;
                if (isset($pages[$data['position'] - 1])) {
                    return;
                }
                abort_unless(count($pages) + 1 === (int) $data['position'], 409);
                $path = $this->stage($data['image']);
                $pages[] = $path;
                $locked->update(['pages' => $pages]);
            });
        } catch (Throwable $exception) {
            if ($path !== null) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }

        return response()->json(['ok' => true]);
    }

    public function finish(Request $request, BountySubmission $submission): JsonResponse
    {
        abort_unless($submission->user_id === $request->user()->id, 403);
        DB::transaction(function () use ($submission): void {
            $bounty = TranslationBounty::query()->lockForUpdate()->findOrFail($submission->translation_bounty_id);
            $locked = BountySubmission::query()->lockForUpdate()->findOrFail($submission->id);
            if ($locked->status === 'review') {
                return;
            }
            abort_unless($bounty->acceptsSubmissions() && $locked->status === 'draft'
                && count($locked->pages) === (int) $locked->expected_pages, 409, 'O prazo terminou ou faltam páginas.');
            $locked->update(['status' => 'review', 'submitted_at' => now()]);
        }, 3);

        return response()->json(['ok' => true]);
    }

    public function submission(Request $request, BountySubmission $submission): View
    {
        $this->authorizePreview($request, $submission);
        $decisions = DB::table('bounty_decisions')->where('bounty_submission_id', $submission->id)->latest('id')->get();

        return view('bounties.submission', compact('submission', 'decisions'));
    }

    public function page(Request $request, BountySubmission $submission, int $page): StreamedResponse
    {
        $this->authorizePreview($request, $submission);
        $path = $submission->pages[$page - 1] ?? null;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, headers: [
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => 'noindex',
        ]);
    }

    public function queue(): View
    {
        return view('bounties.queue', [
            'submissions' => BountySubmission::query()->with('bounty')->where('status', 'review')->oldest('submitted_at')->paginate(20),
            'bounties' => TranslationBounty::query()->where('status', 'open')->latest()->paginate(20, pageName: 'pedidos'),
            'closedBounties' => TranslationBounty::query()->where('status', '!=', 'open')->latest('updated_at')->paginate(20, pageName: 'encerrados'),
        ]);
    }

    public function decide(Request $request, BountySubmission $submission, BountyPayments $payments, CashWallet $cash): RedirectResponse
    {
        abort_if($submission->user_id === $request->user()->id, 403);
        $data = $request->validate(['decision' => 'required|in:approved,changes,rejected', 'reason' => 'required|string|max:2000']);
        $published = [];
        try {
            $changed = DB::transaction(function () use ($request, $submission, $data, $payments, $cash, &$published): bool {
                $bounty = TranslationBounty::query()->lockForUpdate()->findOrFail($submission->translation_bounty_id);
                $locked = BountySubmission::query()->lockForUpdate()->findOrFail($submission->id);
                if ($locked->status === $data['decision']) {
                    return false;
                }
                abort_unless($bounty->status === 'open' && $locked->status === 'review', 409);
                if ($data['decision'] === 'approved') {
                    abort_if(($bounty->isCashReward() || $bounty->usesWallet()) && (! $bounty->acceptsSubmissions() || ! $bounty->hasReward()), 409,
                        'O prazo terminou ou não há recompensa confirmada.');
                    $winner = User::query()->lockForUpdate()->findOrFail($locked->user_id);
                    $recipient = $bounty->isCashReward() ? $payments->recipient($bounty, $winner) : null;
                    $comic = $this->publish($locked, $published);
                    if ($bounty->usesWallet()) {
                        $cash->settle($bounty, $winner);
                    } elseif (! $bounty->isCashReward()) {
                        $winner->increment('bounty_point_adjustment', $bounty->reward_points);
                        DB::table('bounty_contributions')->where('translation_bounty_id', $bounty->id)
                            ->where('status', 'reserved')->update(['status' => 'delivered', 'updated_at' => now()]);
                    }
                    $bounty->update([
                        'status' => 'approved', 'reward_status' => $bounty->isCashReward() ? 'payout_pending' : 'delivered',
                        'payout_recipient' => $recipient,
                        'winner_id' => $winner->id, 'comic_id' => $comic->id,
                    ]);
                    $bounty->submissions()->whereKeyNot($locked->id)->whereIn('status', ['review', 'draft', 'changes'])
                        ->update(['status' => 'closed']);
                }
                $locked->update(['status' => $data['decision']]);
                $bounty->recordDecision($data['decision'], $data['reason'], $request->user(), $locked);

                return true;
            });
        } catch (Throwable $exception) {
            foreach ($published as $path) {
                ImageStore::delete($path);
            }
            throw $exception;
        }
        if ($changed && $user = User::query()->find($submission->user_id)) {
            try {
                $user->notify(new SocialNotification('bounty.review', 'Revisão de tradução', $data['reason'],
                    route('bounties.submissions.show', $submission), '📝'));
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        if ($changed && $data['decision'] === 'approved' && ($bounty = $submission->bounty)->isCashReward()) {
            try {
                $payments->payout($bounty);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return redirect()->route('bounties.submissions.show', $submission)->with('success', 'Decisão registrada.');
    }

    public function close(Request $request, TranslationBounty $bounty, BountyExpiration $expiration): RedirectResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:2000']);
        $expiration->cancel($bounty, $request->user(), $data['reason']);

        return back()->with('success', 'Pedido cancelado.');
    }

    public function correctReference(Request $request, TranslationBounty $bounty, BountySourcePreview $preview): RedirectResponse
    {
        $data = $request->validate([
            'source' => 'required|in:ehentai,other', 'source_url' => 'required|url:http,https|max:2000',
            'reason' => 'required|string|max:2000', 'same_work' => 'accepted',
        ]);
        abort_unless($preview->isReference($data['source_url']), 422);
        $old = DB::transaction(function () use ($request, $bounty, $data): ?string {
            $locked = TranslationBounty::query()->lockForUpdate()->findOrFail($bounty->id);
            abort_unless($locked->status === 'open', 409);
            $old = $locked->thumbnail;
            $locked->update(['source' => $data['source'], 'source_url' => $data['source_url'], 'thumbnail' => null]);
            $locked->recordDecision('reference_corrected', $data['reason'], $request->user());

            return $old;
        });
        ImageStore::delete($old);

        return back()->with('success', 'Referência corrigida.');
    }

    public function runExpiry(BountyExpiration $expiration): RedirectResponse
    {
        $count = $expiration->expire();

        return back()->with('success', $count.' pedido(s) expirado(s).');
    }

    private function termsLocked(TranslationBounty $bounty): bool
    {
        return $bounty->hasReward() || ($bounty->isCashReward()
            && DB::table('bounty_payments')->where('translation_bounty_id', $bounty->id)->exists());
    }

    private function authorizePreview(Request $request, BountySubmission $submission): void
    {
        abort_unless($submission->user_id === $request->user()->id || $request->user()->admin_level >= 1, 404);
    }

    private function stage(UploadedFile $file): string
    {
        $path = $file->store('bounty-submissions', 'local');
        abort_unless($path, 500, 'Não foi possível salvar a página.');

        return $path;
    }

    /** @param list<string> $published */
    private function publish(BountySubmission $submission, array &$published): Comic
    {
        $comic = Comic::query()->create([
            'title' => $submission->title, 'author' => $submission->author,
            'description' => $submission->description, 'user_id' => $submission->user_id,
            'slug' => Comic::generateUniqueSlug($submission->title),
        ]);
        $comic->syncTagNames($submission->tags);
        foreach ($submission->pages as $index => $path) {
            $disk = Storage::disk('local');
            abort_unless($disk->exists($path), 409, 'Uma página da submissão não está disponível.');
            $relative = ImageStore::copyInStorage($disk->path($path), "comics/{$comic->id}");
            $published[] = $relative;
            Page::query()->create(['comic_id' => $comic->id, 'image_path' => $relative, 'page_number' => $index + 1]);
        }
        $comic->update(['image_path' => $published[0]]);

        return $comic;
    }
}
