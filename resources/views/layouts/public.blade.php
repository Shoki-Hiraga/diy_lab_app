<!DOCTYPE html>
<html lang="ja">
<head>
    {{-- robots（noindex）
         ・ステージング（.env の NOINDEX=true）は全ページ noindex
         ・本番でも、一覧に表示できるデータが無いページは noindex
           （「投稿がありません。」を出す投稿カード部品などが @section('noindex') を指定する） --}}
    @if (config('app.noindex'))
    <!-- staging環境noindex -->
    <meta name="robots" content="noindex">
    @elseif (trim($__env->yieldContent('noindex')) !== '')
    <meta name="robots" content="noindex">
    @endif

    <!-- Google Tag Manager -->
    <script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':
    new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],
    j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src=
    'https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);
    })(window,document,'script','dataLayer','GTM-PNGZSLM8');</script>
    <!-- End Google Tag Manager -->

    <link rel="icon" href="{{ asset('favicon.ico') }}" type="image/x-icon">

    <meta charset="utf-8">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    @include('components.seo.ogp')
 
    <title>@yield('title', 'DIY LAB')</title>

    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link
    rel="stylesheet"
    href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css"
    >

    {{-- 共通CSS / JS --}}
    @vite([
        'resources/css/app.css',
        'resources/css/common/header.css',
        'resources/css/common/footer.css',
        'resources/css/common/breadcrumbs.css',
        'resources/css/common/posts-index.base.css',
        'resources/css/common/posts-index.breakpoints.css',
        'resources/css/common/post-card.css',
        'resources/css/common/post-card.breakpoints.css',
        'resources/css/common/posts-comment.base.css',
        'resources/css/common/posts-comment.breakpoints.css',
        'resources/css/common/posts-floating.base.css',
        'resources/css/common/posts-floating.breakpoints.css',
        'resources/css/common/cta-card.css',
        'resources/css/common/search.css',
        'resources/css/common/legal.css',
        'resources/js/app.js'
    ])
    @stack('scripts')

    {{-- 公開用SEO --}}
    <meta name="description" content="@yield('description', 'DIYのアイデア投稿一覧')">
    {{-- canonical：クエリは除く。ただし2ページ目以降はページ番号を残す（1ページ目扱いにしない） --}}
    @php
        $canonicalPage = (int) request()->query('page', 1);
        $canonicalUrl = url()->current() . ($canonicalPage > 1 ? '?page=' . $canonicalPage : '');
    @endphp
    <link rel="canonical" href="{{ $canonicalUrl }}">
</head>

<body class="layout-public">

<!-- Google Tag Manager (noscript) -->
<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-PNGZSLM8"
height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>
<!-- End Google Tag Manager (noscript) -->

    {{-- ▼ ヘッダー（ページ専用ヘッダーがあればそちら、無ければ共通ヘッダー） --}}
    <div class="post-header-wrapper">
        @yield('post-header', View::make('components.common.post-header'))
    </div>

    {{-- パンくずリスト --}}
    @include('components.common.breadcrumbs')

    {{-- ▼ メインコンテンツ --}}
    <main class="main-content">
        @yield('content')
    </main>

    {{-- ナビボタン --}}
    @include('components.common.floating-nav')

    {{-- ▼ フッター --}}
    <footer class="public-footer">
    @include('components.common.post-footer')

    <p class="copyright">&copy; {{ date('Y') }} DIY LAB</p>
    </footer>

</body>
</html>
