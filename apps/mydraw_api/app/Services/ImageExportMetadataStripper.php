<?php

namespace App\Services;

use GdImage;

/**
 * Remove metadados embutidos (prompts SD, EXIF, chunks textuais PNG) apenas
 * para cópias de exportação — não altera arquivos em storage.
 */
class ImageExportMetadataStripper
{
    /** @var list<string> */
    private const PNG_EMBEDDING_CHUNK_TYPES = [
        'tEXt',
        'zTXt',
        'iTXt',
        'eXIf',
        'tIME',
    ];

    public function __construct(
        private readonly ImageMetadataExtractor $metadataExtractor,
    ) {
    }

    public function strip(string $binary): string
    {
        if ($this->isPng($binary)) {
            return $this->stripPngEmbeddingChunks($binary);
        }

        $viaGd = $this->stripViaGdReencode($binary);
        if ($viaGd !== null) {
            return $viaGd;
        }

        return $binary;
    }

    /**
     * Remove só prompts positivo/negativo em PNG A1111; demais formatos ficam inalterados.
     */
    public function stripPrompts(string $binary): string
    {
        if (!$this->isPng($binary)) {
            return $binary;
        }

        return $this->redactPngParameters(
            $binary,
            fn (string $text): ?string => $this->metadataExtractor->redactA1111Prompts($text),
        );
    }

    /**
     * Remove do prompt positivo termos bloqueados em plataformas (configurável via env).
     */
    public function stripPlatformBannedWords(string $binary): string
    {
        if (!$this->isPng($binary)) {
            return $binary;
        }

        /** @var list<string> $words */
        $words = config('post_export.platform_banned_words', []);
        if ($words === []) {
            return $binary;
        }

        return $this->redactPngParameters(
            $binary,
            fn (string $text): ?string => $this->metadataExtractor->sanitizeA1111PositivePromptBannedWords($text, $words),
        );
    }

    private function isPng(string $binary): bool
    {
        return strlen($binary) >= 8 && substr($binary, 0, 8) === "\x89PNG\r\n\x1a\n";
    }

    /**
     * @param  callable(string): ?string  $redactor
     */
    private function redactPngParameters(string $binary, callable $redactor): string
    {
        $len = strlen($binary);
        if ($len < 8) {
            return $binary;
        }

        $out = substr($binary, 0, 8);
        $i   = 8;
        $changed = false;

        while ($i + 8 <= $len) {
            $length = unpack('N', substr($binary, $i, 4))[1];
            $type   = substr($binary, $i + 4, 4);
            $chunkEnd = $i + 8 + $length + 4;
            if ($chunkEnd > $len) {
                break;
            }

            $data = substr($binary, $i + 8, $length);
            $chunk = substr($binary, $i, $chunkEnd - $i);

            $replacement = null;
            if ($type === 'tEXt') {
                $replacement = $this->redactParametersInTextChunkData($data, $redactor);
            } elseif ($type === 'zTXt') {
                $replacement = $this->redactParametersInZtxtChunkData($data, $redactor);
            } elseif ($type === 'iTXt') {
                $replacement = $this->redactParametersInItxtChunkData($data, $redactor);
            }

            if ($replacement !== null) {
                $out .= $this->pngChunk($type, $replacement);
                $changed = true;
            } else {
                $out .= $chunk;
            }

            $i = $chunkEnd;

            if ($type === 'IEND') {
                break;
            }
        }

        return $changed ? $out : $binary;
    }

    /**
     * @param  callable(string): ?string  $redactor
     */
    private function redactParametersInTextChunkData(string $data, callable $redactor): ?string
    {
        $null = strpos($data, "\0");
        if ($null === false) {
            return null;
        }
        $keyword = substr($data, 0, $null);
        if ($keyword !== 'parameters') {
            return null;
        }
        $text = substr($data, $null + 1);
        $redacted = $redactor($text);
        if ($redacted === null || $redacted === $text) {
            return null;
        }

        return 'parameters'."\0".$redacted;
    }

    /**
     * @param  callable(string): ?string  $redactor
     */
    private function redactParametersInZtxtChunkData(string $data, callable $redactor): ?string
    {
        $null = strpos($data, "\0");
        if ($null === false) {
            return null;
        }
        $keyword = substr($data, 0, $null);
        if ($keyword !== 'parameters') {
            return null;
        }
        $method = ord($data[$null + 1] ?? "\xff");
        if ($method !== 0) {
            return null;
        }
        $compressed = substr($data, $null + 2);
        $text = @zlib_decode($compressed);
        if ($text === false || $text === '') {
            return null;
        }
        $redacted = $redactor($text);
        if ($redacted === null || $redacted === $text) {
            return null;
        }
        $recompressed = zlib_encode($redacted, ZLIB_ENCODING_DEFLATE);
        if ($recompressed === false) {
            return null;
        }

        return $keyword."\0".chr(0).$recompressed;
    }

    /**
     * @param  callable(string): ?string  $redactor
     */
    private function redactParametersInItxtChunkData(string $data, callable $redactor): ?string
    {
        $null = strpos($data, "\0");
        if ($null === false) {
            return null;
        }
        $keyword = substr($data, 0, $null);
        if ($keyword !== 'parameters') {
            return null;
        }
        $rest = substr($data, $null + 1);
        if ($rest === '' || strlen($rest) < 2) {
            return null;
        }
        $compressedFlag = ord($rest[0]);
        $compMethod     = ord($rest[1]);
        $p              = 2;
        $langEnd        = strpos($rest, "\0", $p);
        if ($langEnd === false) {
            return null;
        }
        $lang = substr($rest, $p, $langEnd - $p);
        $p    = $langEnd + 1;
        $transEnd = strpos($rest, "\0", $p);
        if ($transEnd === false) {
            return null;
        }
        $translated = substr($rest, $p, $transEnd - $p);
        $p          = $transEnd + 1;
        $textPayload = substr($rest, $p);
        if ($textPayload === '' || $textPayload === false) {
            return null;
        }

        if ($compressedFlag === 0) {
            $text = $textPayload;
        } elseif ($compressedFlag === 1 && $compMethod === 0) {
            $decoded = @zlib_decode($textPayload);
            if ($decoded === false || $decoded === '') {
                return null;
            }
            $text = $decoded;
        } else {
            return null;
        }

        $redacted = $redactor($text);
        if ($redacted === null || $redacted === $text) {
            return null;
        }

        if ($compressedFlag === 0) {
            $newPayload = $redacted;
        } else {
            $recompressed = zlib_encode($redacted, ZLIB_ENCODING_DEFLATE);
            if ($recompressed === false) {
                return null;
            }
            $newPayload = $recompressed;
        }

        return $keyword."\0".chr($compressedFlag).chr($compMethod).$lang."\0".$translated."\0".$newPayload;
    }

    private function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }

    private function stripPngEmbeddingChunks(string $binary): string
    {
        $len = strlen($binary);
        if ($len < 8) {
            return $binary;
        }

        $out = substr($binary, 0, 8);
        $i   = 8;

        while ($i + 8 <= $len) {
            $length = unpack('N', substr($binary, $i, 4))[1];
            $type   = substr($binary, $i + 4, 4);
            $chunkEnd = $i + 8 + $length + 4;
            if ($chunkEnd > $len) {
                break;
            }

            $chunk = substr($binary, $i, $chunkEnd - $i);
            if (!in_array($type, self::PNG_EMBEDDING_CHUNK_TYPES, true)) {
                $out .= $chunk;
            }

            $i = $chunkEnd;

            if ($type === 'IEND') {
                break;
            }
        }

        return $out !== '' ? $out : $binary;
    }

    private function stripViaGdReencode(string $binary): ?string
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }

        $image = @imagecreatefromstring($binary);
        if (!$image instanceof GdImage) {
            return null;
        }

        $mime = $this->detectMime($binary);
        if ($mime === null) {
            imagedestroy($image);

            return null;
        }

        try {
            return $this->encodeGdImage($image, $mime);
        } finally {
            imagedestroy($image);
        }
    }

    private function detectMime(string $binary): ?string
    {
        if ($this->isPng($binary)) {
            return 'image/png';
        }
        if (strlen($binary) >= 3 && substr($binary, 0, 3) === "\xff\xd8\xff") {
            return 'image/jpeg';
        }
        if (strlen($binary) >= 12 && substr($binary, 0, 4) === 'RIFF' && substr($binary, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        if (strlen($binary) >= 6 && (substr($binary, 0, 6) === 'GIF87a' || substr($binary, 0, 6) === 'GIF89a')) {
            return 'image/gif';
        }

        return null;
    }

    private function encodeGdImage(GdImage $image, string $mime): string
    {
        ob_start();

        try {
            switch ($mime) {
                case 'image/jpeg':
                    imagejpeg($image, null, 95);
                    break;
                case 'image/png':
                    imagealphablending($image, false);
                    imagesavealpha($image, true);
                    imagepng($image, null, 6);
                    break;
                case 'image/webp':
                    if (!function_exists('imagewebp')) {
                        throw new \RuntimeException('webp unsupported');
                    }
                    imagewebp($image, null, 92);
                    break;
                case 'image/gif':
                    imagegif($image);
                    break;
                default:
                    throw new \RuntimeException('unsupported mime');
            }

            $encoded = ob_get_clean();
        } catch (\Throwable $e) {
            if (ob_get_level() > 0) {
                ob_end_clean();
            }
            throw $e;
        }

        if ($encoded === false || $encoded === '') {
            throw new \RuntimeException('encode failed');
        }

        return $encoded;
    }
}