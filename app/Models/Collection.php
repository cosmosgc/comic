<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;

class Collection extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'description',
        'user_id',
        'is_public',
        'is_favorites',
        'premium_cover_comic_id',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_public' => 'boolean',
            'is_favorites' => 'boolean',
        ];
    }

    public function comics(): BelongsToMany
    {
        // NOTE: no default order here on purpose. An orderBy('pivot_order')
        // on the relation leaks into exists()/first()/count() subqueries,
        // where the pivot alias is not selected — MySQL throws 1054
        // (SQLite silently tolerates it, so tests can't catch it).
        // Order explicitly at display sites via orderedComics().
        return $this->belongsToMany(Comic::class)
            ->withPivot('order'); // Include the 'order' column in the pivot table
    }

    /**
     * Comics in manual sort order (for display).
     */
    public function orderedComics(): BelongsToMany
    {
        return $this->comics()->orderBy('collection_comic.order');
    }

    protected ?Comic $coverCache = null;

    protected bool $coverLoaded = false;

    /**
     * First comic's cover for cards and headers (memoized per instance).
     */
    public function coverComic(): ?Comic
    {
        if (! $this->coverLoaded) {
            // A caller that already eager-loaded the comics must not
            // trigger an extra query per card.
            $chosen = $this->user?->hasPremium() ? $this->premium_cover_comic_id : null;
            $this->coverCache = $this->relationLoaded('comics')
                ? ($this->comics->firstWhere('id', $chosen) ?? $this->comics->first())
                : ($chosen ? ($this->orderedComics()->where('comics.id', $chosen)->first()
                    ?? $this->orderedComics()->first()) : $this->orderedComics()->first());
            $this->coverLoaded = true;
        }

        return $this->coverCache;
    }

    /**
     * Set the cover directly (used by attachCovers()).
     */
    public function setCoverComic(?Comic $comic): self
    {
        $this->coverCache = $comic;
        $this->coverLoaded = true;

        return $this;
    }

    /**
     * Prime coverComic() for a list of collections with two queries for
     * the whole page (pivot rows, then the covers) instead of one query
     * per card — the profile/likes collection tabs render 10 cards.
     *
     * @param  iterable<int, Collection>  $collections
     */
    public static function attachCovers(iterable $collections): void
    {
        $collections = collect($collections);
        $ids = $collections->pluck('id')->filter()->unique()->values()->all();

        if ($ids === []) {
            return;
        }

        $coverIds = DB::table('collection_comic')
            ->join('collections', 'collections.id', '=', 'collection_comic.collection_id')
            ->leftJoin('users', 'users.id', '=', 'collections.user_id')
            ->whereIn('collection_comic.collection_id', $ids)
            ->orderBy('collection_comic.order')
            ->orderBy('collection_comic.comic_id')
            ->get(['collection_comic.collection_id', 'collection_comic.comic_id',
                'collections.premium_cover_comic_id', 'users.premium_status', 'users.premium_gift_expires_at'])
            ->groupBy('collection_id')
            ->map(function ($rows): int {
                $first = $rows->first();
                $premium = in_array($first->premium_status, ['active', 'trialing'], true)
                    || ($first->premium_gift_expires_at
                        && Carbon::parse($first->premium_gift_expires_at)->isFuture());
                $chosen = $premium ? $first->premium_cover_comic_id : null;

                return (int) ($rows->firstWhere('comic_id', $chosen)?->comic_id ?? $first->comic_id);
            });

        $covers = Comic::whereIn('id', $coverIds->unique()->values()->all())
            ->get()
            ->keyBy('id');

        foreach ($collections as $collection) {
            $collection->setCoverComic($covers->get($coverIds->get((int) $collection->id)));
        }
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopePublic(Builder $query): Builder
    {
        return $query->where('is_public', true);
    }

    public function scopeForUser(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->id);
    }

    /**
     * The owner's built-in Favorites collection (single per user,
     * enforced here rather than by a partial unique index).
     */
    public static function favoritesFor(User $user): self
    {
        return static::firstOrCreate(
            ['user_id' => $user->id, 'is_favorites' => true],
            ['name' => 'Favorites', 'description' => null, 'is_public' => false]
        );
    }

    public function isOwnedBy(?User $user): bool
    {
        return $user !== null && (int) $this->user_id === (int) $user->id;
    }
}
