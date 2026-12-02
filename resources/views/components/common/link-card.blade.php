{{-- =========================================================
     リンクカード（OGP）
     ・$url     : リンク先
     ・$preview : App\Services\LinkPreview の取得結果
                  null  → まだ取得していない（仮のカードを出し、記事ページのJSで差し替える）
                  ok=false → 取得できなかった（URLだけの簡易カード）
     ========================================================= --}}
@php
    $ok = is_array($preview ?? null) && ($preview['ok'] ?? false);
    $host = $preview['host'] ?? preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
    $isVideo = $ok && ($preview['is_video'] ?? false);

    $classes = 'link-card'
        . ($ok ? '' : ' link-card--simple')
        . ($isVideo ? ' link-card--video' : '');
@endphp

<a href="{{ $url }}"
   class="{{ $classes }}"
   target="_blank"
   rel="ugc noopener"
   @if (($preview ?? null) === null) data-link-card-pending="{{ $url }}" @endif>

    <span class="link-card__body">
        <span class="link-card__title">{{ $ok ? $preview['title'] : $url }}</span>

        @if ($ok && ! empty($preview['description']))
            <span class="link-card__desc">{{ $preview['description'] }}</span>
        @endif

        <span class="link-card__site">{{ $ok && ! empty($preview['site_name']) ? $preview['site_name'] : $host }}</span>
    </span>

    @if ($ok && ! empty($preview['image']))
        <span class="link-card__thumb">
            <img src="{{ $preview['image'] }}"
                 alt=""
                 loading="lazy"
                 referrerpolicy="no-referrer"
                 onerror="this.parentNode.remove()">
        </span>
    @endif
</a>
