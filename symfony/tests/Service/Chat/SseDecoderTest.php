<?php

namespace App\Tests\Service\Chat;

use App\Service\Chat\SseDecoder;
use PHPUnit\Framework\TestCase;

final class SseDecoderTest extends TestCase
{
    public function testFeedSplitsCompleteFramesAndKeepsRest(): void
    {
        $decoder = new SseDecoder();
        $frames = $decoder->feed("event: stage\ndata: {\"a\":1}\n\nevent: token\ndata: {\"b\":");
        self::assertSame(['{"a":1}'], $frames);

        $frames = $decoder->feed("2}\n\n");
        self::assertSame(['{"b":2}'], $frames);
        self::assertSame([], $decoder->flush());
    }

    public function testFeedHandlesCrLfAndDoneMarker(): void
    {
        $decoder = new SseDecoder();
        $frames = $decoder->feed("data: {\"choices\":[]}\r\n\r\ndata: [DONE]\r\n\r\n");
        self::assertSame(['{"choices":[]}', '[DONE]'], $frames);
    }

    public function testMultiLineDataIsJoinedAndCommentsIgnored(): void
    {
        $decoder = new SseDecoder();
        $frames = $decoder->feed(": commentaire\n\ndata: ligne1\ndata: ligne2\n\n");
        self::assertSame(["ligne1\nligne2"], $frames);
    }

    public function testFlushReturnsTrailingFrame(): void
    {
        $decoder = new SseDecoder();
        self::assertSame([], $decoder->feed('data: {"x":1}'));
        self::assertSame(['{"x":1}'], $decoder->flush());
        self::assertSame([], $decoder->flush());
    }
}
