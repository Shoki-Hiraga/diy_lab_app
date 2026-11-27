<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Routing\Exceptions\InvalidSignatureException;

// ★ 追加：自分用ミドルウェア
use App\Http\Middleware\EnsureSelfUser;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\RedirectIfAuthenticated;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )

    /*
    |--------------------------------------------------------------------------
    | Middleware Aliases
    |--------------------------------------------------------------------------
    | Laravel 11 では Http/Kernel.php は使われません。
    | この withMiddleware() で alias をすべて定義します。
    */
    ->withMiddleware(function (Middleware $middleware): void {

        $middleware->alias([
            // 未ログイン only（login / register 用）
            'guest'     => RedirectIfAuthenticated::class,

            // 🔥 自分自身の /users/{id} 専用
            'self.user' => EnsureSelfUser::class,
        ]);

        // 利用停止ユーザーは、ログイン中でも次のアクセスでログアウトさせる
        $middleware->web(append: [
            EnsureUserIsActive::class,
        ]);

    })

    ->withExceptions(function (Exceptions $exceptions): void {

        $exceptions->render(function (InvalidSignatureException $e, $request) {
            // メールアドレス変更の確認リンクが期限切れ・改ざんされている場合
            if ($request->routeIs('users.email.confirm') && $request->user()) {
                return redirect()
                    ->route('users.profile.show', $request->user()->id)
                    ->with('error', '確認リンクの有効期限が切れているか、無効です。もう一度メールアドレスを変更してください。');
            }

            return redirect()->route('verification.expired');
        });

    })
    ->create();
