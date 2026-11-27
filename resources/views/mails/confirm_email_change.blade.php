<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <title>メールアドレス変更の確認</title>
</head>
<body>
<p>{{ $username ?? 'ユーザー様' }}</p>

<p>
    DIY LAB のメールアドレス変更を受け付けました。<br>
    以下のURLをクリックすると、このメールアドレスへの変更が完了します。
</p>

<p>
    <a href="{{ $url }}">{{ $url }}</a>
</p>

<p>
    リンクの有効期限は24時間です。<br>
    このメールに心当たりがない場合は、破棄してください（メールアドレスは変更されません）。
</p>

<hr>
<p>
    DIY LAB<br>
    {{ config('app.url') }}
</p>
</body>
</html>
