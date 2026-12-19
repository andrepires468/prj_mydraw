<?php

namespace Tests;

use App\Services\ImageExportMetadataStripper;
use App\Services\ImageMetadataExtractor;

class ImageExportMetadataStripperTest extends TestCase
{
    public function test_strips_png_parameters_chunk_without_dropping_pixels(): void
    {
        $ihdrData = pack('N', 1).pack('N', 1).chr(8).chr(2).chr(0).chr(0).chr(0);
        $ihdr     = $this->pngChunk('IHDR', $ihdrData);

        $paramText = "test prompt\n\nNegative prompt: bad\nSteps: 20, Sampler: DPM++ 2M, Seed: 1, Size: 512x512";
        $textData  = 'parameters'."\0".$paramText;
        $textChunk = $this->pngChunk('tEXt', $textData);

        $rawIdat  = chr(0).chr(255).chr(0).chr(0);
        $idatData = zlib_encode($rawIdat, ZLIB_ENCODING_DEFLATE);
        $this->assertNotFalse($idatData);
        $idat = $this->pngChunk('IDAT', $idatData);
        $iend = $this->pngChunk('IEND', '');

        $png = "\x89PNG\r\n\x1a\n".$ihdr.$textChunk.$idat.$iend;

        $extractor = new ImageMetadataExtractor();
        $this->assertNotNull($extractor->extractStableDiffusionFromBinary($png));

        $stripper  = new ImageExportMetadataStripper($extractor);
        $clean     = $stripper->strip($png);

        $this->assertNull($extractor->extractStableDiffusionFromBinary($clean));
        $this->assertStringContainsString('IDAT', $clean);
        $this->assertStringNotContainsString('parameters', $clean);
    }

    public function test_strip_prompts_keeps_generation_params_without_prompt_text(): void
    {
        $ihdrData = pack('N', 1).pack('N', 1).chr(8).chr(2).chr(0).chr(0).chr(0);
        $ihdr     = $this->pngChunk('IHDR', $ihdrData);

        $paramText = "test prompt\n\nNegative prompt: bad\nSteps: 20, Sampler: DPM++ 2M, Seed: 1, Model: testModel, Size: 512x512";
        $textData  = 'parameters'."\0".$paramText;
        $textChunk = $this->pngChunk('tEXt', $textData);

        $rawIdat  = chr(0).chr(255).chr(0).chr(0);
        $idatData = zlib_encode($rawIdat, ZLIB_ENCODING_DEFLATE);
        $this->assertNotFalse($idatData);
        $idat = $this->pngChunk('IDAT', $idatData);
        $iend = $this->pngChunk('IEND', '');

        $png = "\x89PNG\r\n\x1a\n".$ihdr.$textChunk.$idat.$iend;

        $extractor = new ImageMetadataExtractor();
        $stripper  = new ImageExportMetadataStripper($extractor);
        $clean     = $stripper->stripPrompts($png);

        $meta = $extractor->extractStableDiffusionFromBinary($clean);
        $this->assertNotNull($meta);
        $this->assertNull($meta['metadata_prompt']);
        $this->assertNull($meta['metadata_negative_prompt']);
        $this->assertSame(20, $meta['metadata_steps']);
        $this->assertSame('DPM++ 2M', $meta['metadata_sampler']);
        $this->assertStringContainsString('testModel', (string) $meta['metadata_model']);
        $this->assertStringNotContainsString('test prompt', $clean);
        $this->assertStringNotContainsString('bad', $clean);
        $this->assertStringContainsString('Steps: 20', $clean);
        $this->assertStringContainsString('IDAT', $clean);
    }

    public function test_strip_platform_banned_words_removes_terms_from_positive_prompt_only(): void
    {
        $ihdrData = pack('N', 1).pack('N', 1).chr(8).chr(2).chr(0).chr(0).chr(0);
        $ihdr     = $this->pngChunk('IHDR', $ihdrData);

        $paramText = "beautiful child portrait, forest scene\n\nNegative prompt: bad quality\nSteps: 20, Sampler: DPM++ 2M, Seed: 1, Model: testModel, Size: 512x512";
        $textData  = 'parameters'."\0".$paramText;
        $textChunk = $this->pngChunk('tEXt', $textData);

        $rawIdat  = chr(0).chr(255).chr(0).chr(0);
        $idatData = zlib_encode($rawIdat, ZLIB_ENCODING_DEFLATE);
        $this->assertNotFalse($idatData);
        $idat = $this->pngChunk('IDAT', $idatData);
        $iend = $this->pngChunk('IEND', '');

        $png = "\x89PNG\r\n\x1a\n".$ihdr.$textChunk.$idat.$iend;

        $extractor = new ImageMetadataExtractor();
        $stripper  = new ImageExportMetadataStripper($extractor);
        $clean     = $stripper->stripPlatformBannedWords($png);

        $meta = $extractor->extractStableDiffusionFromBinary($clean);
        $this->assertNotNull($meta);
        $this->assertSame('beautiful portrait, forest scene', $meta['metadata_prompt']);
        $this->assertSame('bad quality', $meta['metadata_negative_prompt']);
        $this->assertStringNotContainsString('child', strtolower((string) $meta['metadata_prompt']));
        $this->assertStringContainsString('Steps: 20', $clean);
        $this->assertStringContainsString('IDAT', $clean);
    }

    private function pngChunk(string $type, string $data): string
    {
        $len = pack('N', strlen($data));
        $crc = pack('N', crc32($type.$data));

        return $len.$type.$data.$crc;
    }
}