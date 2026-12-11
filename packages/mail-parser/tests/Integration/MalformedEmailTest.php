<?php

/**
 * Integration tests for resilient parsing of malformed, non-standard, and edge-case email messages.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

declare(strict_types=1);

namespace PHPdot\Mail\Parser\Tests\Integration;

use PHPdot\Mail\Parser\MailParser;
use PHPUnit\Framework\TestCase;

final class MalformedEmailTest extends TestCase
{
    private function fixture(string $name): string
    {
        $contents = file_get_contents(__DIR__ . '/../Fixtures/' . $name);
        self::assertIsString($contents);

        return $contents;
    }

    public function testGmailNestedMultipart(): void
    {
        $email = MailParser::parse($this->fixture('gmail-nested.eml'));

        self::assertSame('Gmail-style nested email', $email->subject);
        self::assertNotNull($email->text);
        self::assertStringContainsString('plain text version from Gmail', $email->text);
        self::assertNotNull($email->html);
        self::assertStringContainsString('cid:img1', $email->html);

        // Should have inline image + attachment
        self::assertCount(2, $email->attachments);

        $filenames = array_map(fn($a) => $a->filename, iterator_to_array($email->attachments));
        self::assertContains('pixel.gif', $filenames);
        self::assertContains('notes.txt', $filenames);

        // Check dispositions
        $inlineCount = 0;
        $attachmentCount = 0;
        foreach ($email->attachments as $att) {
            if ($att->disposition === 'inline') {
                $inlineCount++;
            } elseif ($att->disposition === 'attachment') {
                $attachmentCount++;
            }
        }
        self::assertSame(1, $inlineCount, 'Expected 1 inline attachment');
        self::assertSame(1, $attachmentCount, 'Expected 1 regular attachment');
    }

    public function testOutlookQuirks(): void
    {
        $email = MailParser::parse($this->fixture('outlook-quirks.eml'));

        self::assertSame('Outlook quirks test', $email->subject);
        self::assertNotNull($email->text);
        self::assertStringContainsString('Outlook email body with quirks', $email->text);
        self::assertCount(1, $email->attachments);
        self::assertNotNull($email->attachments[0]);
        self::assertSame('file.dat', $email->attachments[0]->filename);
    }

    public function testWrongCharsetLabel(): void
    {
        $email = MailParser::parse($this->fixture('wrong-charset.eml'));

        self::assertSame('Wrong charset label', $email->subject);
        self::assertNotNull($email->text);
        // QP decodes =93 and =94 to bytes; body should contain something
        self::assertStringContainsString('smart quotes', $email->text);
    }

    public function testPathTraversalFilename(): void
    {
        $email = MailParser::parse($this->fixture('path-traversal-filename.eml'));

        self::assertSame('Path traversal test', $email->subject);
        self::assertNotNull($email->text);
        self::assertStringContainsString('See attachment', $email->text);
        self::assertCount(1, $email->attachments);
        // The parser keeps only the final path segment; a filename is display data
        self::assertNotNull($email->attachments[0]);
        self::assertSame('passwd', $email->attachments[0]->filename);
    }

    public function testManyReceivedHeaders(): void
    {
        $email = MailParser::parse($this->fixture('many-received-headers.eml'));

        self::assertSame('Many received headers', $email->subject);
        self::assertNotNull($email->text);
        self::assertStringContainsString('Body after many headers', $email->text);

        // Should have 50+ Received headers
        $receivedCount = count($email->received);
        self::assertGreaterThanOrEqual(50, $receivedCount);
    }

    public function testBare8BitHeaders(): void
    {
        $email = MailParser::parse($this->fixture('bare-8bit-headers.eml'));

        self::assertNotNull($email->from);
        self::assertStringContainsString('Jos', $email->from->name);
        self::assertSame('jose@example.com', $email->from->address);
        self::assertNotNull($email->text);
        self::assertStringContainsString('Body with normal UTF-8 content', $email->text);
    }

    public function testMixedLineEndings(): void
    {
        // Construct email with mixed \r\n and \n line endings
        $raw = "From: test@example.com\r\n"
            . "Subject: Mixed endings\n"
            . "Date: Thu, 13 Feb 2020 15:47:25 +0000\r\n"
            . "Content-Type: text/plain\n"
            . "\r\n"
            . "Body line 1\r\n"
            . "Body line 2\n"
            . "Body line 3\r\n";

        $email = MailParser::parse($raw);

        self::assertSame('Mixed endings', $email->subject);
        self::assertNotNull($email->text);
        self::assertStringContainsString('Body line 1', $email->text);
        self::assertStringContainsString('Body line 2', $email->text);
        self::assertStringContainsString('Body line 3', $email->text);
    }

    public function testNoContentTypeMultipart(): void
    {
        // Email with no Content-Type header — should default to text/plain
        $raw = "From: test@example.com\r\n"
            . "Subject: No content type\r\n"
            . "\r\n"
            . "This is a body without Content-Type header.\r\n";

        $email = MailParser::parse($raw);

        self::assertSame('No content type', $email->subject);
        self::assertNotNull($email->text);
        self::assertStringContainsString('body without Content-Type', $email->text);
    }

    public function testTruncatedEmail(): void
    {
        // Email that ends abruptly mid-body
        $raw = "From: test@example.com\r\n"
            . "Subject: Truncated\r\n"
            . "Content-Type: multipart/mixed; boundary=\"trunc\"\r\n"
            . "\r\n"
            . "--trunc\r\n"
            . "Content-Type: text/plain\r\n"
            . "\r\n"
            . "This is some text that gets cut off mid-sen";

        // Should not crash
        $email = MailParser::parse($raw);

        self::assertSame('Truncated', $email->subject);
        self::assertNotNull($email->text);
        self::assertStringContainsString('cut off', $email->text);
    }

    public function testEmptyBody(): void
    {
        // Headers only, no body
        $raw = "From: test@example.com\r\n"
            . "Subject: Empty body\r\n";

        $email = MailParser::parse($raw);

        self::assertSame('Empty body', $email->subject);
        // Text should be null or empty
        self::assertTrue($email->text === null || $email->text === '');
    }

    public function testNullBytesInBody(): void
    {
        // Body containing \x00 bytes
        $raw = "From: test@example.com\r\n"
            . "Subject: Null bytes\r\n"
            . "Content-Type: text/plain\r\n"
            . "\r\n"
            . "Before null\x00After null\r\n";

        // Should parse without crashing
        $email = MailParser::parse($raw);

        self::assertSame('Null bytes', $email->subject);
        self::assertNotNull($email->text);
        self::assertStringContainsString('Before null', $email->text);
    }
}
