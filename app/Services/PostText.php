<?php

namespace App\Services;

use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * 投稿の説明文（テキスト）を表示用に整える
 * ・保存はテキストのまま。表示するときだけ「改行 → <br>」「URL → リンク」に変換する
 * ・文字はすべてエスケープしてから組み立てる（入力されたHTMLやスクリプトは文字として表示）
 * ・URLがあれば、説明文の下にリンクカード（OGP）を出す。URLだけの行はカードに置き換える
 */
class PostText
{
    /** リンクカードを出すURLの上限（説明文1つあたり） */
    public const MAX_CARDS = 3;

    /**
     * URLとみなす文字（半角のみ）
     * ※日本語の文中に続けて書かれても（例：「こちらhttps://example.comを参照」）そこで区切れるように
     */
    private const URL_PATTERN = '~https?://[A-Za-z0-9\-._\~:/?#\[\]@!$&\'()*+,;=%]+~';

    private string $text;

    /** @var array<int, string> */
    private array $cardUrls;

    private ?string $html = null;

    private function __construct(string $text)
    {
        $this->text = str_replace(["\r\n", "\r"], "\n", $text);

        $urls = [];
        foreach (explode("\n", $this->text) as $line) {
            foreach (self::tokenize($line) as $token) {
                if (isset($token['url'])) {
                    $urls[] = $token['url'];
                }
            }
        }
        $this->cardUrls = array_slice(array_values(array_unique($urls)), 0, self::MAX_CARDS);
    }

    public static function make(?string $text): self
    {
        return new self((string) $text);
    }

    /** リンクカードを出すURL（出現順・重複なし・最大 MAX_CARDS 件） */
    public function cardUrls(): array
    {
        return $this->cardUrls;
    }

    /** 表示用のHTML（改行・リンク入り）。カードに置き換えた「URLだけの行」は含まない */
    public function html(): HtmlString
    {
        if ($this->html === null) {
            $lines = [];
            foreach (explode("\n", $this->text) as $line) {
                $trimmed = self::trimSpaces($line);
                if ($trimmed !== '' && in_array($trimmed, $this->cardUrls, true)) {
                    continue; // URLだけの行 → カードに置き換える
                }
                $lines[] = self::renderLine($line);
            }

            // 先頭・末尾の空行は詰める
            while ($lines !== [] && self::trimSpaces($lines[0]) === '') {
                array_shift($lines);
            }
            while ($lines !== [] && self::trimSpaces(end($lines)) === '') {
                array_pop($lines);
            }

            $this->html = implode("<br>\n", $lines);
        }

        return new HtmlString($this->html);
    }

    /** 表示するテキストがあるか（URLだけの説明文は false） */
    public function hasText(): bool
    {
        return (string) $this->html() !== '';
    }

    /** メタ説明・構造化データ用の要約（URLと改行を除いた1行のテキスト） */
    public function summary(int $limit = 120): string
    {
        $plain = preg_replace(self::URL_PATTERN, ' ', $this->text);
        $plain = preg_replace('/[\s　]+/u', ' ', (string) $plain);

        return Str::limit(trim((string) $plain), $limit);
    }

    /* ---------------------------------------------------------------- */

    /** 1行を「文字」と「URL」に分ける */
    private static function tokenize(string $line): array
    {
        $tokens = [];
        $offset = 0;

        preg_match_all(self::URL_PATTERN, $line, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[0] as [$raw, $position]) {
            $url = self::trimUrl($raw);
            if ($url === '') {
                continue;
            }
            if ($position > $offset) {
                $tokens[] = ['text' => substr($line, $offset, $position - $offset)];
            }
            $tokens[] = ['url' => $url];
            $offset = $position + strlen($url);
        }

        if ($offset < strlen($line)) {
            $tokens[] = ['text' => substr($line, $offset)];
        }

        return $tokens;
    }

    private static function renderLine(string $line): string
    {
        $html = '';
        foreach (self::tokenize($line) as $token) {
            $html .= isset($token['url'])
                ? '<a href="' . e($token['url']) . '" target="_blank" rel="ugc noopener">' . e($token['url']) . '</a>'
                : e($token['text']);
        }

        return $html;
    }

    /** URLの末尾に付いた句読点や、対応の取れていない閉じ括弧を外す */
    private static function trimUrl(string $url): string
    {
        $url = rtrim($url, '.,;:!?\'"*');

        foreach (['(' => ')', '[' => ']'] as $open => $close) {
            while (str_ends_with($url, $close) && substr_count($url, $close) > substr_count($url, $open)) {
                $url = rtrim(substr($url, 0, -1), '.,;:!?\'"*');
            }
        }

        // ホスト名が無いもの（例：「https://」だけ）は対象外
        return preg_match('~^https?://[A-Za-z0-9\-._\~%]+~', $url) ? $url : '';
    }

    private static function trimSpaces(string $text): string
    {
        return (string) preg_replace('/^[\s　]+|[\s　]+$/u', '', $text);
    }
}
