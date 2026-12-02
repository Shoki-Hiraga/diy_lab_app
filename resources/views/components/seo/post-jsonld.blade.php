@props([
    'post',
])

@php
$mainImage = optional($post->contents->first())->image_path
    ? asset('fileassets/' . $post->contents->first()->image_path)
    : asset(config('seo.default_image'));

$data = [
    '@context' => 'https://schema.org',
    '@type' => 'BlogPosting',
    'headline' => $post->title,
    'description' => \App\Services\PostText::make(optional($post->contents->first())->comment)->summary(120),
    'image' => [$mainImage],
    'datePublished' => $post->created_at->toIso8601String(),
    'dateModified' => $post->updated_at->toIso8601String(),
    'author' => [
        '@type' => 'Person',
        'name' => $post->user->username,
        'url' => route('creators.show', $post->user),
    ],
    'publisher' => [
        '@type' => 'Organization',
        'name' => 'DIY LAB',
        'logo' => [
            '@type' => 'ImageObject',
            'url' => asset(config('seo.logo')),
        ],
    ],
    'mainEntityOfPage' => [
        '@type' => 'WebPage',
        '@id' => url()->current(),
    ],
];
@endphp

<script type="application/ld+json">
{{-- JSON_HEX_TAG：< > をエスケープし、タイトル等に </script> が含まれてもスクリプトとして実行されないようにする --}}
@json($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG)
</script>
