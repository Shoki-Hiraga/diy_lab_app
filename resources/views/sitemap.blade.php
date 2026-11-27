{!! '<' . '?xml version="1.0" encoding="UTF-8"?' . '>' !!}
@php
    // 日時を sitemap の形式（W3C）に変換
    $w3c = fn ($date) => $date ? \Illuminate\Support\Carbon::parse($date)->toAtomString() : null;
@endphp
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
    {{-- 固定ページ --}}
    <url>
        <loc>{{ route('public.posts.index') }}</loc>
        @if ($latestPost)
        <lastmod>{{ $w3c($latestPost->updated_at) }}</lastmod>
        @endif
        <priority>1.0</priority>
    </url>
    <url><loc>{{ route('categories.index') }}</loc><priority>0.8</priority></url>
    <url><loc>{{ route('tags.index') }}</loc><priority>0.8</priority></url>
    <url><loc>{{ route('difficulties.index') }}</loc><priority>0.8</priority></url>
    <url><loc>{{ route('creators.index') }}</loc><priority>0.8</priority></url>

    {{-- 投稿詳細（公開中のみ） --}}
    @foreach ($posts as $post)
        <url>
            <loc>{{ route('users.posts.show', $post) }}</loc>
            <lastmod>{{ $w3c($post->updated_at) }}</lastmod>
            <priority>0.9</priority>
        </url>
    @endforeach

    {{-- カテゴリ詳細（公開中の投稿があるもののみ） --}}
    @foreach ($categories as $category)
        <url>
            <loc>{{ route('categories.show', $category) }}</loc>
            @if ($category->published_posts_max_updated_at)
            <lastmod>{{ $w3c($category->published_posts_max_updated_at) }}</lastmod>
            @endif
            <priority>0.7</priority>
        </url>
    @endforeach

    {{-- タグ詳細（公開中の投稿があるもののみ） --}}
    @foreach ($tags as $tag)
        <url>
            <loc>{{ route('tags.show', $tag) }}</loc>
            @if ($tag->published_posts_max_updated_at)
            <lastmod>{{ $w3c($tag->published_posts_max_updated_at) }}</lastmod>
            @endif
            <priority>0.5</priority>
        </url>
    @endforeach

    {{-- 難易度別（公開中の投稿があるもののみ） --}}
    @foreach ($difficulties as $difficulty)
        <url>
            <loc>{{ route('difficulties.show', $difficulty) }}</loc>
            @if ($difficulty->published_posts_max_updated_at)
            <lastmod>{{ $w3c($difficulty->published_posts_max_updated_at) }}</lastmod>
            @endif
            <priority>0.5</priority>
        </url>
    @endforeach

    {{-- 投稿者（公開中の投稿がある、利用中のユーザーのみ） --}}
    @foreach ($creators as $creator)
        <url>
            <loc>{{ route('creators.show', $creator) }}</loc>
            @if ($creator->published_posts_max_updated_at)
            <lastmod>{{ $w3c($creator->published_posts_max_updated_at) }}</lastmod>
            @endif
            <priority>0.6</priority>
        </url>
    @endforeach
</urlset>
