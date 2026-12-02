@props([
    'breadcrumbs' => [],
])

@php
if (empty($breadcrumbs)) {
    return;
}

$data = [
    '@context' => 'https://schema.org',
    '@type' => 'BreadcrumbList',
    'itemListElement' => collect($breadcrumbs)->values()->map(function ($crumb, $index) {
        return [
            '@type' => 'ListItem',
            'position' => $index + 1,
            'name' => $crumb['label'],
            'item' => $crumb['url'] ?? null,
        ];
    })->filter(fn ($item) => $item['item'] !== null)->values(),
];
@endphp

<script type="application/ld+json">
{{-- JSON_HEX_TAG：< > をエスケープし、タイトル等に </script> が含まれてもスクリプトとして実行されないようにする --}}
@json($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG)
</script>
