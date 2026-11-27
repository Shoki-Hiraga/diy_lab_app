<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use App\Models\Category;
use App\Models\Difficulty;
use App\Models\Tag;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use App\Services\BreadcrumbService;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();

        // --------------------------------------------
        // 共通：カテゴリ（公開済み投稿があるものだけ）
        // --------------------------------------------
        View::share(
            'categories',
            Category::withCount([
                'publishedPosts' => function ($query) {
                    $query->where('status', 'published');
                }
            ])
            ->has('publishedPosts')
            ->get()
        );

        // --------------------------------------------
        // 共通：難易度（公開済み投稿があるものだけ）
        // --------------------------------------------
        View::share(
            'difficulties',
            Difficulty::withCount([
                'publishedPosts' => function ($query) {
                    $query->where('status', 'published');
                }
            ])
            ->has('publishedPosts')
            ->get()
        );

        // --------------------------------------------
        // 共通：タグ（公開済み投稿があるものだけ）
        // --------------------------------------------
        View::share(
            'tags',
            Tag::has('publishedPosts')->get()
        );

        // --------------------------------------------
        // ✅ 共通：パンくずリスト
        // --------------------------------------------
        View::composer('*', function ($view) {
            $breadcrumbs = app(BreadcrumbService::class)->generate();
            $view->with('breadcrumbs', $breadcrumbs);
        });
    }

    /**
     * 連続送信の回数制限（routes で throttle:名前 として使用）
     */
    protected function configureRateLimiting(): void
    {
        // 新規登録：同じIPから 5回/分・20回/時、同じメールアドレス宛は 5回/時 まで
        // （他人のアドレス宛に確認メールを大量送信されるのを防ぐ）
        RateLimiter::for('register', function (Request $request) {
            $email = Str::lower((string) $request->input('email'));

            $tooMany = function (Request $request) {
                return back()
                    ->withInput($request->except('password', 'password_confirmation'))
                    ->withErrors(['email' => '短時間に登録の操作が続いたため、一時的に受付を止めています。しばらく待ってから再度お試しください。']);
            };

            return [
                Limit::perMinute(5)->by('ip-minute:' . $request->ip())->response($tooMany),
                Limit::perHour(20)->by('ip-hour:' . $request->ip())->response($tooMany),
                Limit::perHour(5)->by('email:' . $email)->response($tooMany),
            ];
        });

        // コメントの投稿・編集・削除：1ユーザー 10回/分 まで
        RateLimiter::for('comments', function (Request $request) {
            return Limit::perMinute(10)->by('comments:' . ($request->user()?->id ?: $request->ip()));
        });

        // いいね・ブックマーク：1ユーザー 60回/分 まで
        RateLimiter::for('reactions', function (Request $request) {
            return Limit::perMinute(60)->by('reactions:' . ($request->user()?->id ?: $request->ip()));
        });
    }
}
