<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

use BCC\Core\PeepSo\PeepSoGroupWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** A new community's name and description are stored as the member typed them. */
#[CoversClass(PeepSoGroupWriter::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NewGroupTextTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function texts(): array
    {
        return [
            'plain'            => ['Cosmos builders'],
            'quotes'           => ['Rock \'n\' "Roll"'],
            'backslashes'      => ['C:\new\table \\\\server'],
            'a last backslash' => ['ends with \\'],
        ];
    }

    #[DataProvider('texts')]
    public function testTheTextArrivesAsTyped(string $text): void
    {
        require_once __DIR__ . '/Stubs/new-group-stubs.php';

        self::assertSame(1, PeepSoGroupWriter::createPlainGroup(7, $text, 'About: ' . $text, 0));
        self::assertSame([['name' => $text, 'description' => 'About: ' . $text]], $GLOBALS['__ng']);
    }
}
