<div class="post-reactions">

    {{-- 公開中の投稿だけ、いいね・ブックマークを押せるようにする（下書きは数だけ表示） --}}
    @php
        $canReact = auth()->check() && $post->status === \App\Models\Post::STATUS_PUBLISHED;
    @endphp

    {{-- いいね --}}
    @if ($canReact)
        <form method="POST"
              action="{{ route('posts.reaction', [$post, 'like']) }}"
              class="reaction-form"
              data-type="like">
            @csrf
            <button type="submit"
                    class="reaction-btn like
                    {{ $post->isReactedByCurrentUser('like') ? 'active' : '' }}">
                🔨 <span class="reaction-count">{{ $post->reactionCount('like') }}</span>
            </button>
        </form>
    @else
        <span>🔨 {{ $post->reactionCount('like') }}</span>
    @endif


    {{-- ブックマーク --}}
    @if ($canReact)
        <form method="POST"
              action="{{ route('posts.reaction', [$post, 'bookmark']) }}"
              class="reaction-form"
              data-type="bookmark">
            @csrf
            <button type="submit"
                    class="reaction-btn bookmark
                    {{ $post->isReactedByCurrentUser('bookmark') ? 'active' : '' }}">
                📌 <span class="reaction-count">{{ $post->reactionCount('bookmark') }}</span>
            </button>
        </form>
    @else
        <span>📌 {{ $post->reactionCount('bookmark') }}</span>
    @endif

</div>
