<?php

/**
 * Unit tests for ChatStreamController::sseDataLine, the encoder of one SSE data line.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\ChatStreamController;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The data line is the JSON payload, unescaped slashes and unicode, closed by a blank line.
 */
class ChatStreamSseDataLineTest extends TestCase
{
    /**
     * Call the protected encoder on a controller built without its dependencies.
     *
     * @param array<string, mixed> $payload The payload to encode.
     *
     * @return string The encoded line.
     */
    private function encode(array $payload): string
    {
        $reflection = new ReflectionClass(ChatStreamController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $method     = $reflection->getMethod('sseDataLine');

        return (string) $method->invoke($controller, $payload);
    }//end encode()

    /**
     * A payload becomes one data line followed by the blank line that ends the event.
     *
     * @return void
     */
    public function testEncodesThePayloadAsOneDataLine(): void
    {
        $line = $this->encode(payload: ['text' => 'héllo / <b>"x"</b>', 'n' => 2]);

        self::assertSame(expected: 'data: {"text":"héllo / <b>\"x\"</b>","n":2}'."\n\n", actual: $line);
    }//end testEncodesThePayloadAsOneDataLine()

    /**
     * An empty payload is an empty JSON array, still closed by a blank line.
     *
     * @return void
     */
    public function testEncodesAnEmptyPayload(): void
    {
        self::assertSame(expected: "data: []\n\n", actual: $this->encode(payload: []));
    }//end testEncodesAnEmptyPayload()
}//end class
