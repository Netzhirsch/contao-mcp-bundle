<?php

declare(strict_types=1);

namespace Netzhirsch\ContaoMcpBundle\Tests\Unit\Tool\File;

use Netzhirsch\ContaoMcpBundle\Tool\File\ImportantPartTool;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What file_set_important_part accepts. Contao stores the important part
 * relative (0–1) and ignores one without area; contao/image refuses a box
 * that leaves the picture. A refused value has to say why in a way a model
 * can act on — above all when it sent pixels.
 */
#[CoversClass(ImportantPartTool::class)]
final class ImportantPartNormaliseTest extends TestCase
{
    public function testAcceptsARelativeBox(): void
    {
        self::assertSame(
            ['x' => 0.3, 'y' => 0.08, 'width' => 0.4, 'height' => 0.32],
            ImportantPartTool::normalise(['x' => .3, 'y' => .08, 'width' => .4, 'height' => .32]),
        );
    }

    public function testAllZeroIsTheReset(): void
    {
        self::assertSame(
            ['x' => 0.0, 'y' => 0.0, 'width' => 0.0, 'height' => 0.0],
            ImportantPartTool::normalise(['x' => 0, 'y' => 0, 'width' => 0, 'height' => 0]),
        );
    }

    public function testNumericStringsAndAJsonObjectAreTaken(): void
    {
        self::assertSame(
            ['x' => 0.0, 'y' => 0.25, 'width' => 1.0, 'height' => 0.5],
            ImportantPartTool::normalise('{"x": "0", "y": "0.25", "width": 1, "height": "0.5"}'),
        );
    }

    /**
     * The briefed acceptance case: x 0.8 + width 0.5 leaves the picture.
     */
    public function testABoxLeavingThePictureIsRefused(): void
    {
        $result = ImportantPartTool::normalise(['x' => 0.8, 'y' => 0, 'width' => 0.5, 'height' => 0.5]);

        self::assertIsString($result);
        self::assertStringContainsString('x + width is 1.3', $result);
    }

    public function testARoundingErrorPastTheEdgeIsCutBack(): void
    {
        $result = ImportantPartTool::normalise(['x' => 0.3, 'y' => 0, 'width' => 0.700004, 'height' => 1]);

        self::assertIsArray($result);
        self::assertEqualsWithDelta(0.7, $result['width'], 1e-9);
    }

    public function testPixelsAreRecognisedAndExplained(): void
    {
        $result = ImportantPartTool::normalise(['x' => 300, 'y' => 80, 'width' => 400, 'height' => 320], [1000, 1250]);

        self::assertIsString($result);
        self::assertStringContainsString('not pixels', $result);
        self::assertStringContainsString('1000 × 1250 px', $result);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function refused(): iterable
    {
        yield 'null' => [null];
        yield 'list' => [[0.1, 0.1, 0.5, 0.5]];
        yield 'missing height' => [['x' => 0, 'y' => 0, 'width' => 1]];
        yield 'boolean' => [['x' => true, 'y' => 0, 'width' => 1, 'height' => 1]];
        yield 'negative' => [['x' => -0.1, 'y' => 0, 'width' => 0.5, 'height' => 0.5]];
        yield 'no area' => [['x' => 0.2, 'y' => 0.2, 'width' => 0, 'height' => 0.5]];
        yield 'unknown key' => [['x' => 0, 'y' => 0, 'width' => 1, 'height' => 1, 'left' => 0]];
        yield 'not finite' => [['x' => 0, 'y' => 0, 'width' => 'NAN', 'height' => 1]];
    }

    #[DataProvider('refused')]
    public function testRefuses(mixed $value): void
    {
        self::assertIsString(ImportantPartTool::normalise($value));
    }
}
