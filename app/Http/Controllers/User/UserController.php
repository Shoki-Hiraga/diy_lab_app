<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\UserSocialLink;
use App\Models\SocialPlatform;
use App\Notifications\ConfirmEmailChange;
use App\Services\ImageCompressor;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function update(Request $request, $id)
    {
        if (Auth::id() != $id) {
            abort(403, 'アクセス権がありません');
        }

        $user = User::findOrFail($id);

        /* =====================
         * 入力チェック（保存より先に行う）
         * ===================== */
        $validated = $request->validate([
            'username'       => ['required', 'string', 'max:255', Rule::unique('users', 'username')->ignore($user->id)],
            'email'          => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'profile'        => ['nullable', 'string', 'max:500'],
            'icon'           => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'social_links'   => ['nullable', 'array'],
            'social_links.*' => ['nullable', 'string', 'max:255', 'url:http,https'],
        ], [], [
            'username'       => 'ユーザー名',
            'email'          => 'メールアドレス',
            'profile'        => '自己紹介',
            'icon'           => 'アイコン画像',
            'social_links.*' => 'SNSリンクのURL',
        ]);

        // 実在するSNSだけを対象にする
        $platformIds = SocialPlatform::pluck('id')->all();
        $socialLinks = collect($validated['social_links'] ?? [])->only($platformIds);

        /* =====================
         * アイコン（圧縮して保存。位置情報などのEXIFは除去される）
         * ===================== */
        $newIcon = null;
        if ($request->hasFile('icon')) {
            try {
                $path = ImageCompressor::compressAndStore(
                    $request->file('icon'),
                    'icons',
                    'public_fileassets',
                    40,
                    400
                );
            } catch (\InvalidArgumentException $e) {
                return back()
                    ->withErrors(['icon' => $e->getMessage()])
                    ->withInput();
            }

            $newIcon = basename($path);
        }

        $oldIcon = null;

        try {
            DB::transaction(function () use ($user, $validated, $newIcon, $socialLinks, &$oldIcon) {

                /* =====================
                 * ユーザー基本情報（メールアドレスは確認後に変更）
                 * ===================== */
                $user->update([
                    'username' => $validated['username'],
                ]);

                /* =====================
                 * プロフィール
                 * ===================== */
                $profile = UserProfile::firstOrCreate(['user_id' => $user->id]);

                $profileData = ['profile' => $validated['profile'] ?? null];

                if ($newIcon) {
                    $oldIcon = $profile->profile_image_url;
                    $profileData['profile_image_url'] = $newIcon;
                }

                $profile->update($profileData);

                /* =====================
                 * SNSリンク
                 * ===================== */
                foreach ($socialLinks as $platformId => $url) {

                    // 空なら削除
                    if (!$url) {
                        UserSocialLink::where('user_id', $user->id)
                            ->where('social_platforms_id', $platformId)
                            ->delete();
                        continue;
                    }

                    UserSocialLink::updateOrCreate(
                        [
                            'user_id' => $user->id,
                            'social_platforms_id' => $platformId,
                        ],
                        [
                            'url' => $url,
                        ]
                    );
                }
            });
        } catch (\Throwable $e) {
            // 保存に失敗したら、今回アップロードしたアイコンは消しておく
            if ($newIcon) {
                Storage::disk('public_fileassets')->delete('icons/' . $newIcon);
            }
            throw $e;
        }

        // 古いアイコンは保存が成功してから削除
        if ($oldIcon) {
            Storage::disk('public_fileassets')->delete('icons/' . $oldIcon);
        }

        $redirect = redirect()->route('users.profile.show', $user->id);

        /* =====================
         * メールアドレス変更：新しいアドレスに確認メールを送り、
         * リンクを開いた時点で変更する（打ち間違いや他人のアドレスで締め出されないように）
         * ===================== */
        $newEmail = Str::lower(trim($validated['email']));

        if ($newEmail !== Str::lower($user->email)) {
            try {
                $this->sendEmailChangeConfirmation($user, $newEmail);
            } catch (\Throwable $e) {
                report($e);

                return $redirect
                    ->with('success', 'プロフィールを更新しました。')
                    ->with('error', '確認メールを送信できなかったため、メールアドレスは変更されていません。');
            }

            return $redirect->with(
                'success',
                'プロフィールを更新しました。新しいメールアドレスに確認メールを送りました。メール内のリンクを開くと変更が完了します。'
            );
        }

        return $redirect->with('success', 'プロフィールを更新しました！');
    }

    public function show($id)
    {
        if (Auth::id() != $id) {
            abort(403, 'アクセス権がありません');
        }

        $user = User::with(['profile', 'socialLinks.platform'])->findOrFail($id);
        $platforms = SocialPlatform::all();

        return view('users.profile.show', compact('user', 'platforms'));
    }

    /**
     * メールアドレス変更の確認（メール内リンクから）
     */
    public function confirmEmail(Request $request, $id)
    {
        if (Auth::id() != $id) {
            abort(403, 'アクセス権がありません');
        }

        $user = User::findOrFail($id);

        try {
            $newEmail = Crypt::decryptString((string) $request->query('email'));
        } catch (DecryptException $e) {
            abort(403, '確認リンクが無効です');
        }

        $redirect = redirect()->route('users.profile.show', $user->id);

        // 確認待ちの間に他の人が同じアドレスを使い始めていないか
        $taken = User::where('email', $newEmail)
            ->where('id', '!=', $user->id)
            ->exists();

        if ($taken) {
            return $redirect->with('error', 'このメールアドレスは既に使用されているため、変更できませんでした。');
        }

        $user->forceFill([
            'email'             => $newEmail,
            'email_verified_at' => now(),
        ])->save();

        return $redirect->with('success', 'メールアドレスを変更しました！');
    }

    /**
     * 新しいメールアドレス宛に、変更確認リンクを送る
     */
    private function sendEmailChangeConfirmation(User $user, string $newEmail): void
    {
        $url = URL::temporarySignedRoute(
            'users.email.confirm',
            now()->addMinutes((int) config('auth.verification.expire', 60)),
            [
                'id'    => $user->id,
                'email' => Crypt::encryptString($newEmail),
            ]
        );

        Notification::route('mail', $newEmail)
            ->notify(new ConfirmEmailChange($url, $user->username));
    }
}
