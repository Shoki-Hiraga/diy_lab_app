<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\ImageManager;
use Intervention\Image\Drivers\Gd\Driver;

class ImageCompressor
{
    /**
     * 投稿画像の上限（幅・容量）
     * ※投稿フォームのブラウザ側変換（form-image-optimizer）も、この値を使って同じ形に縮小する
     */
    public const POST_MAX_WIDTH = 1200;
    public const POST_MAX_KB = 60;

    public static function compressAndStore(
        UploadedFile $file,
        string $path,
        string $disk = 'public_fileassets',
        int $maxKb = self::POST_MAX_KB,
        int $maxWidth = self::POST_MAX_WIDTH
    ): string {
        // 🔒 画像以外は拒否
        if (! Str::startsWith($file->getMimeType(), 'image/')) {
            throw new \InvalidArgumentException('画像ファイルのみ対応しています');
        }

        // 🔒 解像度チェック（先に）
        [$width, $height, $type] = getimagesize($file->getPathname());

        if ($width > 6000 || $height > 6000) {
            throw new \InvalidArgumentException('画像の解像度が大きすぎます');
        }

        // ⚡ ブラウザ側で変換済み（上限以内のJPEG）なら、再圧縮せずにそのまま保存する
        //    撮影位置などのメタデータだけは、ここで必ず取り除く
        $optimized = self::alreadyOptimizedJpeg($file->getPathname(), (int) $type, (int) $width, $maxKb, $maxWidth);

        if ($optimized !== null) {
            return self::store($optimized, $path, $disk);
        }

        // ここから重い処理（ブラウザ側で変換できなかった画像はこちらで圧縮する）
        $manager = new ImageManager(new Driver());
        $image = $manager->read($file->getPathname());

        // サイズが大きすぎる場合はリサイズ
        // ※JPEGに再変換するため、撮影位置などのEXIF情報は残らない
        $image->scaleDown(width: $maxWidth);
        $quality  = 90;
        $maxBytes = $maxKb * 1024;

        do {
            $encoded = $image->toJpeg($quality);
            $quality -= 5;
        } while ($encoded->size() > $maxBytes && $quality > 10);

        return self::store((string) $encoded, $path, $disk);
    }

    private static function store(string $bytes, string $path, string $disk): string
    {
        $filename = uniqid() . '.jpg';
        $fullPath = $path . '/' . $filename;

        Storage::disk($disk)->put($fullPath, $bytes);

        return $fullPath;
    }

    /**
     * 再圧縮が不要なJPEG（幅・容量が上限以内）なら、メタデータを取り除いた中身を返す。
     * 条件を満たさない・解析できない場合は null（＝従来の圧縮処理へ）
     */
    private static function alreadyOptimizedJpeg(
        string $pathname,
        int $type,
        int $width,
        int $maxKb,
        int $maxWidth
    ): ?string {
        if ($type !== IMAGETYPE_JPEG || $width > $maxWidth) {
            return null;
        }

        $size = filesize($pathname);
        if ($size === false || $size > $maxKb * 1024) {
            return null;
        }

        $data = file_get_contents($pathname);
        if ($data === false) {
            return null;
        }

        $hasExif  = false;
        $stripped = self::stripJpegMetadata($data, $hasExif);
        if ($stripped === null) {
            return null;
        }

        // 回転情報付きの画像は、従来処理で画素ごと正しい向きに直す
        if ($hasExif && self::exifOrientation($pathname) !== 1) {
            return null;
        }

        return $stripped;
    }

    /**
     * JPEGからメタデータ（EXIF・XMP・コメント等）を取り除く。画素データには触れない。
     * ・残す：画像の表示に必要な部分（APP0・APP14・量子化/ハフマンテーブル・画像データ）
     * ・捨てる：APP1〜APP13・APP15・COM、画像の終端より後ろに付いたデータ
     * 解析できない場合は null
     */
    private static function stripJpegMetadata(string $data, bool &$hasExif): ?string
    {
        $len = strlen($data);
        if ($len < 4 || $data[0] !== "\xFF" || $data[1] !== "\xD8") {
            return null;
        }

        $out = "\xFF\xD8";
        $pos = 2;

        while ($pos < $len) {
            if ($data[$pos] !== "\xFF") {
                return null;
            }

            // 0xFF の連続（詰め物）を読み飛ばす
            while ($pos < $len && $data[$pos] === "\xFF") {
                $pos++;
            }
            if ($pos >= $len) {
                return null;
            }

            $marker = ord($data[$pos]);
            $pos++;

            // 長さを持たないマーカー（画像データより前には本来出てこない）
            if ($marker === 0xD9 || $marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                return null;
            }

            if ($pos + 2 > $len) {
                return null;
            }
            $segmentLength = (ord($data[$pos]) << 8) | ord($data[$pos + 1]);
            if ($segmentLength < 2 || $pos + $segmentLength > $len) {
                return null;
            }

            $segment = substr($data, $pos, $segmentLength);
            $pos += $segmentLength;

            if ($marker === 0xE1 && substr($segment, 2, 6) === "Exif\0\0") {
                $hasExif = true;
            }

            $isMetadata = ($marker >= 0xE1 && $marker <= 0xED) || $marker === 0xEF || $marker === 0xFE;
            if (! $isMetadata) {
                $out .= "\xFF" . chr($marker) . $segment;
            }

            // SOS：ここから先は画像データ。終端（EOI）までをそのままコピーする
            if ($marker === 0xDA) {
                $eoi = strpos($data, "\xFF\xD9", $pos);
                if ($eoi === false) {
                    return null;
                }

                return $out . substr($data, $pos, $eoi + 2 - $pos);
            }
        }

        return null;
    }

    /**
     * EXIFの向き（1＝回転なし）。読めない環境・読めない画像は null
     */
    private static function exifOrientation(string $pathname): ?int
    {
        if (! function_exists('exif_read_data')) {
            return null;
        }

        $exif = @exif_read_data($pathname);
        if (! is_array($exif)) {
            return null;
        }

        return (int) ($exif['Orientation'] ?? 1);
    }
}
