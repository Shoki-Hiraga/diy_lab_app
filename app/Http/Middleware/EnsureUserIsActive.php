<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * 利用停止中（is_active = false）のユーザーがログイン状態のままなら、
 * その場でログアウトさせる（ログイン済みのセッションにも停止を反映するため）
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->isActive()) {
            Auth::guard('web')->logout();

            $request->session()->invalidate();
            $request->session()->regenerateToken();

            $message = 'このアカウントは現在ご利用いただけません。';

            if ($request->expectsJson()) {
                abort(403, $message);
            }

            return redirect()
                ->route('login')
                ->withErrors(['email' => $message]);
        }

        return $next($request);
    }
}
