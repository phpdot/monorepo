<?php

/**
 * Integration tests for structured header parsing including Received hops, DKIM, SPF, and Authentication-Results.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

declare(strict_types=1);

namespace PHPdot\Mail\Parser\Tests\Integration;

use PHPdot\Mail\Parser\MailParser;
use PHPdot\Mail\Parser\Result\AuthResult;
use PHPdot\Mail\Parser\Result\DkimSignature;
use PHPdot\Mail\Parser\Result\ReceivedHop;
use PHPdot\Mail\Parser\Result\SpfResult;
use PHPUnit\Framework\TestCase;

final class StructuredHeadersTest extends TestCase
{
    private function fixture(string $name): string
    {
        $contents = file_get_contents(__DIR__ . '/../Fixtures/' . $name);
        self::assertIsString($contents);

        return $contents;
    }

    public function testReceivedHopsParsed(): void
    {
        $email = MailParser::parse($this->fixture('auth-headers.eml'));

        self::assertCount(2, $email->received);
        self::assertInstanceOf(ReceivedHop::class, $email->received[0]);
        self::assertInstanceOf(ReceivedHop::class, $email->received[1]);
    }

    public function testFirstReceivedHopDetails(): void
    {
        $email = MailParser::parse($this->fixture('auth-headers.eml'));

        $hop = $email->received[0];
        self::assertSame('mail-sor-f41.google.com', $hop->from);
        self::assertSame('209.85.220.41', $hop->fromIp);
        self::assertSame('mx.example.com', $hop->by);
        self::assertSame('ESMTPS', $hop->with);
        self::assertSame('recipient@example.com', $hop->for);
        self::assertNotNull($hop->date);
        self::assertSame('2024-01-15', $hop->date->format('Y-m-d'));
        self::assertNotEmpty($hop->raw);
    }

    public function testSecondReceivedHopDetails(): void
    {
        $email = MailParser::parse($this->fixture('auth-headers.eml'));

        $hop = $email->received[1];
        self::assertSame('sender-server.example.com', $hop->from);
        self::assertSame('192.168.1.100', $hop->fromIp);
        self::assertSame('mail-sor-f41.google.com', $hop->by);
        self::assertSame('SMTP', $hop->with);
    }

    public function testDkimSignatureParsed(): void
    {
        $email = MailParser::parse($this->fixture('auth-headers.eml'));

        self::assertCount(1, $email->dkim);
        self::assertInstanceOf(DkimSignature::class, $email->dkim[0]);

        $dkim = $email->dkim[0];
        self::assertSame('1', $dkim->version);
        self::assertSame('rsa-sha256', $dkim->algorithm);
        self::assertSame('example.com', $dkim->domain);
        self::assertSame('selector2024', $dkim->selector);
        self::assertSame('relaxed/relaxed', $dkim->canonicalization);
        self::assertSame('from:to:subject:date:message-id', $dkim->headers);
        self::assertNotNull($dkim->signature);
        self::assertNotNull($dkim->bodyHash);
        self::assertNotEmpty($dkim->raw);
    }

    public function testDkimSignatureWhitespaceStripped(): void
    {
        $email = MailParser::parse($this->fixture('auth-headers.eml'));

        $dkim = $email->dkim[0];
        // b= and bh= should have whitespace stripped (base64 folding)
        self::assertStringNotContainsString(' ', $dkim->signature ?? '');
        self::assertStringNotContainsString("\n", $dkim->signature ?? '');
        self::assertStringNotContainsString(' ', $dkim->bodyHash ?? '');
    }

    public function testSpfResultParsed(): void
    {
        $email = MailParser::parse($this->fixture('auth-headers.eml'));

        self::assertNotNull($email->spf);
        self::assertInstanceOf(SpfResult::class, $email->spf);
        self::assertSame('pass', $email->spf->result);
        self::assertSame('209.85.220.41', $email->spf->ip);
        self::assertSame('example.com', $email->spf->domain);
        self::assertNotEmpty($email->spf->raw);
    }

    public function testAuthenticationResultsParsed(): void
    {
        $email = MailParser::parse($this->fixture('auth-headers.eml'));

        self::assertCount(1, $email->authResults);
        self::assertInstanceOf(AuthResult::class, $email->authResults[0]);

        $auth = $email->authResults[0];
        self::assertSame('mx.example.com', $auth->server);
        self::assertSame('pass', $auth->dkim);
        self::assertSame('example.com', $auth->dkimDomain);
        self::assertSame('pass', $auth->spf);
        self::assertSame('sender@example.com', $auth->spfDomain);
        self::assertSame('pass', $auth->dmarc);
        self::assertSame('example.com', $auth->dmarcDomain);
        self::assertNotEmpty($auth->raw);
    }

    public function testNoAuthHeadersReturnsEmptyDefaults(): void
    {
        $email = MailParser::parse($this->fixture('simple-text.eml'));

        self::assertSame([], $email->dkim);
        self::assertNull($email->spf);
        self::assertSame([], $email->authResults);
    }

    public function testReceivedHopsFromManyReceivedFixture(): void
    {
        $email = MailParser::parse($this->fixture('many-received-headers.eml'));

        self::assertGreaterThanOrEqual(50, count($email->received));
        self::assertInstanceOf(ReceivedHop::class, $email->received[0]);
        self::assertNotEmpty($email->received[0]->raw);
    }

    public function testHeaderConvenienceMethods(): void
    {
        $email = MailParser::parse($this->fixture('auth-headers.eml'));

        // header() returns single value
        self::assertSame('Email with authentication headers', $email->header('Subject'));
        self::assertNull($email->header('X-NonExistent'));

        // hasHeader()
        self::assertTrue($email->hasHeader('DKIM-Signature'));
        self::assertTrue($email->hasHeader('Received-SPF'));
        self::assertFalse($email->hasHeader('X-NonExistent'));

        // headerAll() for multi-value
        $received = $email->headerAll('Received');
        self::assertCount(2, $received);
    }

    public function testReferencesParseAsArray(): void
    {
        $raw = "Subject: Thread test\r\n";
        $raw .= "Message-ID: <msg3@example.com>\r\n";
        $raw .= "In-Reply-To: <msg2@example.com>\r\n";
        $raw .= "References: <msg1@example.com> <msg2@example.com>\r\n";
        $raw .= "\r\nBody.";

        $email = MailParser::parse($raw);

        self::assertSame('msg2@example.com', $email->inReplyTo);
        self::assertCount(2, $email->references);
        self::assertSame('msg1@example.com', $email->references[0]);
        self::assertSame('msg2@example.com', $email->references[1]);
    }

    public function testEmptyReferencesIsEmptyArray(): void
    {
        $email = MailParser::parse($this->fixture('simple-text.eml'));

        self::assertSame([], $email->references);
    }

    public function testStreamingParityForAuthHeaders(): void
    {
        $path = __DIR__ . '/../Fixtures/auth-headers.eml';
        $raw = file_get_contents($path);
        self::assertIsString($raw);

        $stringEmail = MailParser::parse($raw);

        $stream = fopen($path, 'r');
        self::assertIsResource($stream);
        $parser = new MailParser();
        $streamEmail = $parser->parseStream($stream);
        fclose($stream);

        // Verify structured headers match
        self::assertCount(count($stringEmail->received), $streamEmail->received);
        self::assertCount(count($stringEmail->dkim), $streamEmail->dkim);

        if ($stringEmail->spf !== null) {
            self::assertNotNull($streamEmail->spf);
            self::assertSame($stringEmail->spf->result, $streamEmail->spf->result);
            self::assertSame($stringEmail->spf->ip, $streamEmail->spf->ip);
        }

        self::assertCount(count($stringEmail->authResults), $streamEmail->authResults);
        if (count($stringEmail->authResults) > 0) {
            self::assertSame(
                $stringEmail->authResults[0]->dkim,
                $streamEmail->authResults[0]->dkim,
            );
        }
    }
}
