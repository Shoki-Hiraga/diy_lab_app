<?php

namespace App\Http\Controllers;

use App\Models\Post;
use App\Models\Category;
use App\Services\LinkPreview;
use App\Services\PostText;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Carbon\Carbon;

class PostPublicController extends Controller
{
    /**
     * 公開トップ：投稿一覧
     */
    public function index()
    {
        $posts = Post::published()
            ->withListRelations()
            ->withCommentCount()
            ->with(['user.profile', 'contents'])
            ->latest()
            ->paginate(30);

        return view('posts.public_index', compact('posts'));
    }

    /**
     * 公開用 投稿詳細
     */
    public function show(Post $post, Request $request, LinkPreview $linkPreview)
    {
        $post = Post::published()
            ->whereKey($post->id)
            ->withCommentCount()
            ->with([
                'categories',
                'tools',
                'tags',
                'contents',
                'user.profile',
                'rootComments.user',
                'rootComments.replies.user',
            ])
            ->firstOrFail();

        // ★ PVカウント判定
        if ($this->shouldCountPv($post, $request)) {
            $post->incrementView();
        }

        // 説明文（改行・リンク）と、リンクカード用にキャッシュ済みのOGP情報
        // ※まだ取得していないURLは仮のカードを出し、ページ表示後に linkCards() で取得して差し替える
        $texts = $post->contents->mapWithKeys(fn ($content) => [$content->id => PostText::make($content->comment)]);

        $previews = [];
        $hasPendingCards = false;
        foreach ($texts->flatMap(fn (PostText $text) => $text->cardUrls())->unique() as $url) {
            if ($preview = $linkPreview->cached($url)) {
                $previews[$url] = $preview;
            } else {
                $hasPendingCards = true;
            }
        }

        return view('posts.public_show', compact('post', 'texts', 'previews', 'hasPendingCards'));
    }

    /**
     * 記事内のリンクカード（OGP）をまとめて返す（記事ページの表示後にJSから呼ぶ）
     * ・対象は、その記事の説明文に書かれたURLだけ（任意のURLは受け付けない）
     * ・時間がかかりすぎないよう、新しく取りに行くのは約10秒まで。残りは次回に回す
     */
    public function linkCards(Post $post, LinkPreview $linkPreview)
    {
        $post = Post::published()->whereKey($post->id)->with('contents')->firstOrFail();

        $urls = $post->contents
            ->flatMap(fn ($content) => PostText::make($content->comment)->cardUrls())
            ->unique()
            ->take(30);

        $startedAt = microtime(true);
        $cards = [];

        foreach ($urls as $url) {
            $preview = $linkPreview->cached($url);

            if ($preview === null) {
                if (microtime(true) - $startedAt > 10) {
                    continue;
                }
                $preview = $linkPreview->get($url);
            }

            $cards[$url] = view('components.common.link-card', ['url' => $url, 'preview' => $preview])->render();
        }

        return response()->json(['cards' => $cards]);
    }

    /**
     * PVをカウントすべきか判定
     */
    private function shouldCountPv(Post $post, Request $request): bool
    {
        // ----------------------------
        // ① BOT除外
        // ----------------------------
        $userAgent = strtolower($request->userAgent() ?? '');

        $botKeywords = [
            'bot',
            'crawl',
            'spider',
            'slurp',
            'bingpreview',
            'facebookexternalhit',
        ];

        foreach ($botKeywords as $keyword) {
            if (str_contains($userAgent, $keyword)) {
                return false;
            }
        }

        // ----------------------------
        // ② 同一ユーザー / IP 1日1PV
        // ----------------------------
        $date = Carbon::today()->toDateString();

        if (Auth::check()) {
            $key = "pv:user:" . Auth::id() . ":post:{$post->id}:{$date}";
        } else {
            $ip = $request->ip();
            $key = "pv:guest:{$ip}:post:{$post->id}:{$date}";
        }

        if (Cache::has($key)) {
            return false;
        }

        // 当日いっぱいまで有効
        Cache::put($key, true, now()->endOfDay());

        return true;
    }
}
