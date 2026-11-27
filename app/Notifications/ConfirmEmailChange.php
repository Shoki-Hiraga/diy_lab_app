<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * メールアドレス変更の確認メール（新しいアドレス宛に送る）
 * リンクを開いた時点で変更が完了する
 */
class ConfirmEmailChange extends Notification
{
    public function __construct(
        private string $url,
        private string $username,
    ) {
    }

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('メールアドレス変更の確認')
            ->view('mails.confirm_email_change', [
                'url'      => $this->url,
                'username' => $this->username,
            ]);
    }
}
