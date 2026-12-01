<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Speed (bug hunt 2): standard Apache gzips HTML but not JSON, so the app's catalog, chapters and
 * mocks went out uncompressed (about 5 times bigger). Checked by hand in a real Apache (Docker).
 */
class HtaccessCompressionTest extends TestCase
{
    public function test_the_api_json_and_the_website_are_compressed_but_not_pdfs(): void
    {
        $htaccess = (string) file_get_contents(__DIR__.'/../../public/.htaccess');
        $line = preg_match('/<IfModule mod_deflate\.c>\s*AddOutputFilterByType DEFLATE ([^\n]+)\s*<\/IfModule>/', $htaccess, $m) === 1 ? $m[1] : '';
        $this->assertNotSame('', $line, 'compression block');

        $types = preg_split('/\s+/', trim($line)) ?: [];
        foreach (['application/json', 'text/html', 'text/css', 'image/svg+xml'] as $type) {
            $this->assertContains($type, $types);
        }
        // Already compressed, and the review PDF is streamed in parts (Range requests).
        $this->assertNotContains('application/pdf', $types);
    }
}
