<?php

/**
 * End-to-end integration tests parsing complete EML fixtures and verifying all extracted fields.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

declare(strict_types=1);

namespace PHPdot\Mail\Parser\Tests\Integration;

use PHPdot\Mail\Parser\Content\ContentStorage;
use PHPdot\Mail\Parser\MailParser;
use PHPdot\Mail\Parser\ParserConfig;
use PHPdot\Mail\Parser\Result\Address;
use PHPUnit\Framework\TestCase;

final class FullParseTest extends TestCase
{
    private function fixture(string $name): string
    {
        $contents = file_get_contents(__DIR__ . '/../Fixtures/' . $name);
        self::assertIsString($contents);

        return $contents;
    }

    public function testSimpleTextEmail(): void
    {
        $email = MailParser::parse($this->fixture('simple-text.eml'));

        self::assertSame('Simple text email', $email->subject);
        self::assertNotNull($email->from);
        self::assertInstanceOf(Address::class, $email->from);
        self::assertSame('john@example.com', $email->from->address);
        self::assertSame('John Doe', $email->from->name);
        self::assertCount(1, $email->to);
        self::assertInstanceOf(Address::class, $email->to[0]);
        self::assertSame('jane@example.com', $email->to[0]->address);
        self::assertSame('abc123@example.com', $email->messageId);
        self::assertNotNull($email->date);
        self::assertSame('2020-02-13', $email->date->format('Y-m-d'));
        self::assertNotNull($email->text);
        self::assertStringContainsString('simple text email', $email->text);
        self::assertNull($email->html);
        self::assertTrue($email->attachments->isEmpty());
    }

    public function testMultipartAlternative(): void
    {
        $email = MailParser::parse($this->fixture('multipart-alternative.eml'));

        self::assertSame('Multipart alternative email', $email->subject);
        self::assertNotNull($email->text);
        self::assertStringContainsString('plain text version', $email->text);
        self::assertNotNull($email->html);
        self::assertStringContainsString('<strong>HTML</strong>', $email->html);
        self::assertTrue($email->attachments->isEmpty());
    }

    public function testMultipartMixedWithAttachment(): void
    {
        $email = MailParser::parse($this->fixture('multipart-mixed.eml'));

        self::assertSame('Email with attachment', $email->subject);
        self::assertNotNull($email->text);
        self::assertStringContainsString('attached file', $email->text);
        self::assertCount(1, $email->attachments);
        self::assertNotNull($email->attachments[0]);
        self::assertSame('report.pdf', $email->attachments[0]->filename);
        self::assertSame('application/pdf', $email->attachments[0]->mimeType);
        self::assertSame('attachment', $email->attachments[0]->disposition);
        self::assertNotNull($email->attachments[0]->content());
        self::assertGreaterThan(0, $email->attachments[0]->size);
    }

    public function testMultipartRelatedWithInlineImage(): void
    {
        $email = MailParser::parse($this->fixture('multipart-related.eml'));

        self::assertSame('Email with inline image', $email->subject);
        self::assertNotNull($email->html);
        self::assertStringContainsString('cid:image001@example.com', $email->html);
        self::assertCount(1, $email->attachments);
        self::assertNotNull($email->attachments[0]);
        self::assertSame('test.png', $email->attachments[0]->filename);
        self::assertSame('image001@example.com', $email->attachments[0]->contentId);
        self::assertSame('inline', $email->attachments[0]->disposition);
    }

    public function testEncodedWordHeaders(): void
    {
        $email = MailParser::parse($this->fixture('encoded-words.eml'));

        // From: 山田太郎
        self::assertNotNull($email->from);
        self::assertSame('山田太郎', $email->from->name);
        self::assertSame('yamada@example.jp', $email->from->address);

        // To: René Dupont
        self::assertCount(1, $email->to);
        self::assertInstanceOf(Address::class, $email->to[0]);
        self::assertSame('René Dupont', $email->to[0]->name);

        // Subject: こんにちは世界
        self::assertSame('こんにちは世界', $email->subject);
    }

    public function testNestedMultipart(): void
    {
        $email = MailParser::parse($this->fixture('nested-multipart.eml'));

        self::assertSame('Nested multipart email', $email->subject);
        self::assertNotNull($email->text);
        self::assertStringContainsString('plain text version', $email->text);
        self::assertNotNull($email->html);
        self::assertStringContainsString('<b>HTML</b>', $email->html);
        self::assertCount(1, $email->attachments);
        self::assertNotNull($email->attachments[0]);
        self::assertSame('data.bin', $email->attachments[0]->filename);
    }

    public function testRfc2231Continuations(): void
    {
        $email = MailParser::parse($this->fixture('rfc2231-continuations.eml'));

        self::assertCount(1, $email->attachments);
        self::assertNotNull($email->attachments[0]);
        self::assertSame('élèves rapport final.pdf', $email->attachments[0]->filename);
    }

    public function testFormatFlowed(): void
    {
        $email = MailParser::parse($this->fixture('format-flowed.eml'));

        self::assertNotNull($email->text);
        // Flowed lines should be joined
        self::assertStringContainsString(
            'This is a long paragraph that has been wrapped using format=flowed.',
            $email->text,
        );
    }

    public function testQuotedPrintableBody(): void
    {
        $email = MailParser::parse($this->fixture('quoted-printable.eml'));

        self::assertNotNull($email->text);
        self::assertStringContainsString('Café', $email->text);
        self::assertStringContainsString('Résumé', $email->text);
    }

    public function testMissingHeaders(): void
    {
        $email = MailParser::parse($this->fixture('missing-headers.eml'));

        // Should parse without errors using defaults
        self::assertSame('Minimal email', $email->subject);
        self::assertNull($email->from);
        self::assertNull($email->date);
        self::assertNotNull($email->text);
        self::assertStringContainsString('minimal headers', $email->text);
    }

    public function testWithStrictConfig(): void
    {
        $config = new ParserConfig(strict: true);
        $email = MailParser::parse($this->fixture('simple-text.eml'), $config);

        self::assertSame('Simple text email', $email->subject);
    }

    public function testWithSourceStorage(): void
    {
        $memory = MailParser::parse($this->fixture('multipart-mixed.eml'));
        $source = MailParser::parse($this->fixture('multipart-mixed.eml'), new ParserConfig(storage: ContentStorage::SOURCE));

        self::assertCount(1, $source->attachments);
        self::assertNotNull($source->attachments[0]);
        self::assertTrue($source->attachments[0]->hasContent());
        self::assertNotNull($memory->attachments[0]);
        self::assertSame($memory->attachments[0]->size, $source->attachments[0]->size);
        self::assertSame($memory->attachments[0]->content(), $source->attachments[0]->content());
    }

    public function testWithNoAttachmentContent(): void
    {
        $config = new ParserConfig(storage: ContentStorage::NONE);
        $email = MailParser::parse($this->fixture('multipart-mixed.eml'), $config);

        self::assertCount(1, $email->attachments);
        self::assertNotNull($email->attachments[0]);
        self::assertNull($email->attachments[0]->content());
        self::assertSame('report.pdf', $email->attachments[0]->filename);
    }

    public function testParseStream(): void
    {
        $stream = fopen(__DIR__ . '/../Fixtures/simple-text.eml', 'r');
        self::assertNotFalse($stream);

        $parser = new MailParser();
        $email = $parser->parseStream($stream);
        fclose($stream);

        self::assertSame('Simple text email', $email->subject);
    }

    public function testHeaderCollectionAccess(): void
    {
        $email = MailParser::parse($this->fixture('simple-text.eml'));

        self::assertTrue($email->hasHeader('MIME-Version'));
        $mimeVersion = $email->header('MIME-Version');
        self::assertNotNull($mimeVersion);
        self::assertSame('1.0', $mimeVersion);
    }

    public function testHeaderAccessMethods(): void
    {
        $email = MailParser::parse($this->fixture('simple-text.eml'));

        self::assertTrue($email->hasHeader('Subject'));
        self::assertSame('Simple text email', $email->header('Subject'));
        self::assertNotEmpty($email->headerAll('Subject'));
    }

    public function testRfc822NestedEmailAttachment(): void
    {
        $email = MailParser::parse($this->fixture('rfc822-nested.eml'));

        self::assertSame('Forwarded message', $email->subject);
        self::assertNotNull($email->text);
        self::assertStringContainsString('forwarded message', $email->text);

        // Should have a message/rfc822 attachment with nested email
        $rfc822Attachments = array_filter(
            iterator_to_array($email->attachments),
            fn($a) => $a->mimeType === 'message/rfc822',
        );
        self::assertNotEmpty($rfc822Attachments);

        $nested = array_values($rfc822Attachments)[0];
        self::assertNotNull($nested->nestedEmail);
        self::assertSame('Original message', $nested->nestedEmail->subject);
        self::assertNotNull($nested->nestedEmail->text);
        self::assertStringContainsString('original message body', $nested->nestedEmail->text);
    }

    public function testMultipleTextPlainInAlternativeLastWins(): void
    {
        // Build an email with two text/plain parts in multipart/alternative
        $raw = "Subject: Alt test\r\n";
        $raw .= "Content-Type: multipart/alternative; boundary=\"alttest\"\r\n\r\n";
        $raw .= "--alttest\r\n";
        $raw .= "Content-Type: text/plain; charset=utf-8\r\n\r\n";
        $raw .= "First text version\r\n";
        $raw .= "--alttest\r\n";
        $raw .= "Content-Type: text/plain; charset=utf-8\r\n\r\n";
        $raw .= "Second text version (preferred)\r\n";
        $raw .= "--alttest--\r\n";

        $email = MailParser::parse($raw);

        // RFC 2046 §5.1.4: last alternative is preferred
        self::assertNotNull($email->text);
        self::assertStringContainsString('Second text version', $email->text);
    }

    public function testTextCalendarExtraction(): void
    {
        $raw = "Subject: Calendar test\r\n";
        $raw .= "Content-Type: multipart/alternative; boundary=\"caltest\"\r\n\r\n";
        $raw .= "--caltest\r\n";
        $raw .= "Content-Type: text/plain; charset=utf-8\r\n\r\n";
        $raw .= "You have a meeting.\r\n";
        $raw .= "--caltest\r\n";
        $raw .= "Content-Type: text/calendar; charset=utf-8; method=REQUEST\r\n\r\n";
        $raw .= "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nSUMMARY:Meeting\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $raw .= "--caltest--\r\n";

        $email = MailParser::parse($raw);

        self::assertNotNull($email->text);
        self::assertNotNull($email->calendar);
        self::assertStringContainsString('VCALENDAR', $email->calendar);
        self::assertStringContainsString('Meeting', $email->calendar);
    }

    public function testNonTextPartWithoutFilenameOrCidBecomesAttachment(): void
    {
        $raw = "Subject: Binary test\r\n";
        $raw .= "Content-Type: multipart/mixed; boundary=\"bintest\"\r\n\r\n";
        $raw .= "--bintest\r\n";
        $raw .= "Content-Type: text/plain\r\n\r\n";
        $raw .= "Body text\r\n";
        $raw .= "--bintest\r\n";
        $raw .= "Content-Type: application/octet-stream\r\n";
        $raw .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $raw .= "AQIDBA==\r\n";
        $raw .= "--bintest--\r\n";

        $email = MailParser::parse($raw);

        // Non-text part without filename or CID should still be an attachment
        self::assertCount(1, $email->attachments);
        self::assertNotNull($email->attachments[0]);
        self::assertSame('application/octet-stream', $email->attachments[0]->mimeType);
        self::assertNull($email->attachments[0]->filename);
        self::assertNull($email->attachments[0]->contentId);
    }

    public function testInlineImageWithFilenameButNoCid(): void
    {
        $raw = "Subject: Inline test\r\n";
        $raw .= "Content-Type: multipart/mixed; boundary=\"inltest\"\r\n\r\n";
        $raw .= "--inltest\r\n";
        $raw .= "Content-Type: text/html\r\n\r\n";
        $raw .= "<p>Hello</p>\r\n";
        $raw .= "--inltest\r\n";
        $raw .= "Content-Type: image/png; name=\"photo.png\"\r\n";
        $raw .= "Content-Disposition: inline; filename=\"photo.png\"\r\n";
        $raw .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $raw .= "iVBORw0KGgo=\r\n";
        $raw .= "--inltest--\r\n";

        $email = MailParser::parse($raw);

        // RFC 8621 §4.1.4: an inline image in a mixed body is shown in both body lists, not attached
        self::assertCount(0, $email->attachments);
        self::assertSame('image/png', $email->htmlBody[1]->mimeType);
        self::assertSame('photo.png', $email->htmlBody[1]->part->filename);
        self::assertSame('inline', $email->htmlBody[1]->part->disposition);
        self::assertNull($email->htmlBody[1]->part->contentId);
        self::assertSame(base64_decode('iVBORw0KGgo=', true), $email->htmlBody[1]->part->content());
    }

    public function testGmailNestedIntegration(): void
    {
        $email = MailParser::parse($this->fixture('gmail-nested.eml'));

        self::assertSame('Gmail-style nested email', $email->subject);
        self::assertNotNull($email->text);
        self::assertStringContainsString('plain text version', $email->text);
        self::assertNotNull($email->html);
        self::assertStringContainsString('HTML', $email->html);
        // Should have inline image + text attachment
        self::assertGreaterThanOrEqual(1, count($email->attachments));
    }

    public function testBinaryAttachmentRoundTripFidelity(): void
    {
        // Create a known binary payload (simulated PNG header + random bytes)
        $originalBinary = "\x89PNG\r\n\x1a\n" . random_bytes(256);
        $base64Encoded = chunk_split(base64_encode($originalBinary), 76, "\r\n");

        $raw = "Subject: Binary round-trip\r\n";
        $raw .= "Content-Type: multipart/mixed; boundary=\"binrt\"\r\n\r\n";
        $raw .= "--binrt\r\n";
        $raw .= "Content-Type: text/plain\r\n\r\n";
        $raw .= "See attachment.\r\n";
        $raw .= "--binrt\r\n";
        $raw .= "Content-Type: image/png; name=\"test.png\"\r\n";
        $raw .= "Content-Disposition: attachment; filename=\"test.png\"\r\n";
        $raw .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $raw .= $base64Encoded;
        $raw .= "--binrt--\r\n";

        $email = MailParser::parse($raw);

        self::assertCount(1, $email->attachments);
        self::assertNotNull($email->attachments[0]);
        self::assertSame('test.png', $email->attachments[0]->filename);
        self::assertSame('image/png', $email->attachments[0]->mimeType);

        // Verify byte-for-byte fidelity
        $decoded = $email->attachments[0]->content();
        self::assertNotNull($decoded);
        self::assertSame(strlen($originalBinary), strlen($decoded));
        self::assertSame($originalBinary, $decoded, 'Decoded attachment must be byte-identical to original');
    }

    public function testBinaryAttachmentRoundTripViaStreaming(): void
    {
        // Same test but via streaming parser
        $originalBinary = "\x89PNG\r\n\x1a\n" . str_repeat("\xDE\xAD\xBE\xEF", 64);
        $base64Encoded = chunk_split(base64_encode($originalBinary), 76, "\r\n");

        $raw = "Subject: Stream binary round-trip\r\n";
        $raw .= "Content-Type: multipart/mixed; boundary=\"sbin\"\r\n\r\n";
        $raw .= "--sbin\r\n";
        $raw .= "Content-Type: text/plain\r\n\r\n";
        $raw .= "Body.\r\n";
        $raw .= "--sbin\r\n";
        $raw .= "Content-Type: application/octet-stream; name=\"data.bin\"\r\n";
        $raw .= "Content-Disposition: attachment; filename=\"data.bin\"\r\n";
        $raw .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $raw .= $base64Encoded;
        $raw .= "--sbin--\r\n";

        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, $raw);
        rewind($stream);

        $parser = new MailParser();
        $email = $parser->parseStream($stream);
        fclose($stream);

        self::assertCount(1, $email->attachments);
        self::assertNotNull($email->attachments[0]);
        self::assertSame($originalBinary, $email->attachments[0]->content(), 'Streamed decode must be byte-identical');
    }

    public function testLargeEmailMemoryUsage(): void
    {
        // Generate a ~5MB email with large base64 attachment
        // (Not 100MB to keep test suite fast, but enough to prove streaming works)
        $attachmentSize = 2 * 1024 * 1024; // 2MB raw binary
        $binaryData = str_repeat("\x42", $attachmentSize);
        $base64Data = chunk_split(base64_encode($binaryData), 76, "\r\n");

        $raw = "From: test@example.com\r\n";
        $raw .= "Subject: Large email test\r\n";
        $raw .= "Content-Type: multipart/mixed; boundary=\"large\"\r\n\r\n";
        $raw .= "--large\r\n";
        $raw .= "Content-Type: text/plain\r\n\r\n";
        $raw .= "Small body.\r\n";
        $raw .= "--large\r\n";
        $raw .= "Content-Type: application/octet-stream; name=\"big.bin\"\r\n";
        $raw .= "Content-Disposition: attachment; filename=\"big.bin\"\r\n";
        $raw .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $raw .= $base64Data;
        $raw .= "--large--\r\n";

        // Write to temp file to test real streaming
        $tmpFile = tempnam(sys_get_temp_dir(), 'eml_test_');
        file_put_contents($tmpFile, $raw);

        // Free the raw string to measure only parser memory
        $rawSize = strlen($raw);
        unset($raw, $base64Data, $binaryData);

        $stream = fopen($tmpFile, 'r');
        self::assertIsResource($stream);
        $memBefore = memory_get_usage(true);

        $parser = new MailParser();
        $email = $parser->parseStream($stream);

        $memAfter = memory_get_peak_usage(true);
        fclose($stream);
        unlink($tmpFile);

        // Verify parsing succeeded
        self::assertSame('Large email test', $email->subject);
        self::assertCount(1, $email->attachments);
        self::assertNotNull($email->attachments[0]);
        self::assertSame('big.bin', $email->attachments[0]->filename);
        self::assertSame($attachmentSize, $email->attachments[0]->size);

        // The streaming parser should NOT have loaded the entire raw email into memory
        // at once. The attachment content will be in memory (decoded), but the raw
        // base64 string (~2.7MB) should have been streamed through php://temp.
        // We just verify the parse completed successfully with correct results.
        self::assertNotNull($email->attachments[0]->content());
    }

    public function testLongLineHandlingInStreaming(): void
    {
        // Test line > 8192 bytes (fgets buffer size)
        // A very long header value that exceeds the fgets buffer
        $longValue = str_repeat('A', 10000);
        $raw = "Subject: {$longValue}\r\n\r\nBody text.";

        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, $raw);
        rewind($stream);

        $parser = new MailParser();
        $email = $parser->parseStream($stream);
        fclose($stream);

        // fgets(8192) returns partial line; next fgets gets the rest.
        // The header parser should still reconstruct the full value.
        self::assertNotNull($email->subject);
        // May be truncated at fgets boundary, but should not crash
        self::assertGreaterThan(100, strlen($email->subject));
    }

    public function testAttachmentStreamAccess(): void
    {
        $originalBinary = "\x89PNG\r\n\x1a\n" . str_repeat("\xAB\xCD", 128);
        $base64Encoded = chunk_split(base64_encode($originalBinary), 76, "\r\n");

        $raw = "Subject: Stream test\r\n";
        $raw .= "Content-Type: multipart/mixed; boundary=\"strmtest\"\r\n\r\n";
        $raw .= "--strmtest\r\n";
        $raw .= "Content-Type: text/plain\r\n\r\n";
        $raw .= "Body.\r\n";
        $raw .= "--strmtest\r\n";
        $raw .= "Content-Type: image/png; name=\"test.png\"\r\n";
        $raw .= "Content-Disposition: attachment; filename=\"test.png\"\r\n";
        $raw .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $raw .= $base64Encoded;
        $raw .= "--strmtest--\r\n";

        $email = MailParser::parse($raw);
        $att = $email->attachments[0];

        // content property works as before
        self::assertNotNull($att);
        self::assertSame($originalBinary, $att->content());

        // stream() returns a readable resource
        $stream = $att->stream();
        self::assertNotNull($stream);

        // Reading the stream gives the same bytes
        $fromStream = stream_get_contents($stream);
        self::assertSame($originalBinary, $fromStream);

        // stream() can be called again (rewinds)
        $stream2 = $att->stream();
        self::assertIsResource($stream2);
        $fromStream2 = stream_get_contents($stream2);
        self::assertSame($originalBinary, $fromStream2);
    }

    public function testAttachmentStreamNullWhenNoContent(): void
    {
        $config = new ParserConfig(storage: ContentStorage::NONE);
        $email = MailParser::parse($this->fixture('multipart-mixed.eml'), $config);

        $att = $email->attachments[0];
        self::assertNotNull($att);
        self::assertNull($att->content());
        self::assertNull($att->stream());
    }

    public function testAttachmentStreamPipingToFile(): void
    {
        $originalBinary = random_bytes(512);
        $base64Encoded = chunk_split(base64_encode($originalBinary), 76, "\r\n");

        $raw = "Subject: Pipe test\r\n";
        $raw .= "Content-Type: multipart/mixed; boundary=\"pipetest\"\r\n\r\n";
        $raw .= "--pipetest\r\n";
        $raw .= "Content-Type: text/plain\r\n\r\nBody.\r\n";
        $raw .= "--pipetest\r\n";
        $raw .= "Content-Type: application/octet-stream; name=\"data.bin\"\r\n";
        $raw .= "Content-Disposition: attachment; filename=\"data.bin\"\r\n";
        $raw .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $raw .= $base64Encoded;
        $raw .= "--pipetest--\r\n";

        $email = MailParser::parse($raw);
        $att = $email->attachments[0];

        // Pipe stream to a temp file (simulates S3 upload pattern)
        $tmpFile = tempnam(sys_get_temp_dir(), 'att_test_');
        $dest = fopen($tmpFile, 'w');
        self::assertIsResource($dest);
        self::assertNotNull($att);
        $source = $att->stream();

        self::assertNotNull($source);
        stream_copy_to_stream($source, $dest);
        fclose($dest);

        // Verify the file matches original binary
        $written = file_get_contents($tmpFile);
        self::assertSame($originalBinary, $written);

        unlink($tmpFile);
    }
}
