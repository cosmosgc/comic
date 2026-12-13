@php($showPremiumBadge = $post->author?->hasPremium() && $post->author->show_premium_badge)

<article @class([
             'border-b px-4 py-3 transition hover:cursor-pointer',
             'premium-highlight border-amber-400/25 bg-zinc-900/70 hover:bg-zinc-900' => $showPremiumBadge,
             'border-zinc-800 hover:bg-zinc-900/40' => ! $showPremiumBadge,
         ])
         data-thread-url="{{ route('posts.show', $post) }}">
    @include('posts.content', ['post' => $post, 'likedPostIds' => $likedPostIds ?? [], 'bookmarkedPostIds' => $bookmarkedPostIds ?? []])
</article>
