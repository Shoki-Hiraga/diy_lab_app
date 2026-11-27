<?php

/*
|--------------------------------------------------------------------------
| SEO用の既定画像（OGP・構造化データ）
|--------------------------------------------------------------------------
| public/images/ogp/default.png・logo.png があればそれを使い、
| 無ければサイトのロゴ（static/images/DIY_LAB_low.png）で代用する。
| OGP用には 1200×630 の画像を images/ogp/default.png に置くのがおすすめ。
*/

return [

    'default_image' => is_file(public_path('images/ogp/default.png'))
        ? 'images/ogp/default.png'
        : 'static/images/DIY_LAB_low.png',

    'logo' => is_file(public_path('images/ogp/logo.png'))
        ? 'images/ogp/logo.png'
        : 'static/images/DIY_LAB_low.png',

];
