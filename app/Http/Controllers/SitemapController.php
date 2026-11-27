<?php

namespace App\Http\Controllers;

use App\Models\Post;
use App\Models\Category;
use App\Models\Difficulty;
use App\Models\Tag;
use App\Models\User;

class SitemapController extends Controller
{
    /**
     * sitemap.xml
     * ・公開中の投稿だけを載せる（下書き・非公開は載せない）
     * ・カテゴリ／タグ／難易度／投稿者は、公開中の投稿があるものだけ
     * ・投稿者は利用停止中（is_active = false）を除く（ページが404になるため）
     * ・lastmod は「投稿が最後に編集された日時」
     */
    public function index()
    {
        $posts = Post::published()
            ->latest('updated_at')
            ->get(['id', 'updated_at']);

        $categories = Category::has('publishedPosts')
            ->withMax('publishedPosts', 'updated_at')
            ->get();

        $tags = Tag::has('publishedPosts')
            ->withMax('publishedPosts', 'updated_at')
            ->get();

        $difficulties = Difficulty::has('publishedPosts')
            ->withMax('publishedPosts', 'updated_at')
            ->get();

        $creators = User::where('is_active', true)
            ->has('publishedPosts')
            ->withMax('publishedPosts', 'updated_at')
            ->get();

        return response()->view('sitemap', [
            'posts'        => $posts,
            'latestPost'   => $posts->first(),
            'categories'   => $categories,
            'tags'         => $tags,
            'difficulties' => $difficulties,
            'creators'     => $creators,
        ])->header('Content-Type', 'application/xml; charset=UTF-8');
    }
}
