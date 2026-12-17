<?php

declare(strict_types=1);

namespace Netzhirsch\ContaoMcpBundle\Tests\Unit\Service;

use Netzhirsch\ContaoMcpBundle\Service\NamedArguments;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * AK-421: entity_field_patch flipped tl_article.published from '0' to '1',
 * AuditedUpdater spread the string into article_update(?bool $published), and
 * strict_types answered with a TypeError the caller only saw as save_failed.
 */
#[CoversClass(NamedArguments::class)]
final class NamedArgumentsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, mixed, mixed}>
     */
    public static function storedForms(): iterable
    {
        yield 'checkbox on, as the column holds it' => ['published', '1', true];
        yield 'checkbox off' => ['published', '0', false];
        yield 'checkbox off, char(1) column' => ['published', '', false];
        yield 'checkbox as a word' => ['published', 'True', true];
        yield 'checkbox already bool' => ['published', false, false];
        yield 'checkbox as int' => ['published', 1, true];
        yield 'sorting as text' => ['sorting', '128', 128];
        yield 'sorting with spaces' => ['sorting', ' 256 ', 256];
        yield 'sorting already int' => ['sorting', 64, 64];
        yield 'text as number' => ['title', 42, '42'];
        yield 'text stays text' => ['title', 'Über uns', 'Über uns'];
        yield 'a list stays a list' => ['groups', [1, 2], [1, 2]];
        yield 'mixed is left to the tool' => ['extras', 'anything', 'anything'];
        yield 'null means "do not change"' => ['published', null, null];
    }

    #[DataProvider('storedForms')]
    public function testStoredFormsBecomeTheDeclaredType(string $name, mixed $value, mixed $expected): void
    {
        $coerced = NamedArguments::coerce(self::method(), ['id' => 7, $name => $value]);

        self::assertSame($expected, $coerced[$name]);
        self::assertSame(7, $coerced['id']);
    }

    /**
     * @return iterable<string, array{string, mixed, string}>
     */
    public static function unreadable(): iterable
    {
        yield 'a checkbox word that means nothing' => ['published', 'ja', 'true or false'];
        yield 'a checkbox with 2' => ['published', '2', 'true or false'];
        yield 'a sorting with a unit' => ['sorting', '12px', 'a whole number'];
        yield 'a list in its stored form' => ['groups', 'a:1:{i:0;i:3;}', 'a list or object'];
        yield 'text given a list' => ['title', ['a'], 'text'];
    }

    #[DataProvider('unreadable')]
    public function testUnreadableValuesAreRefusedByName(string $name, mixed $value, string $expected): void
    {
        try {
            NamedArguments::coerce(self::method(), [$name => $value]);
            self::fail('expected a refusal');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('"'.$name.'"', $e->getMessage());
            self::assertStringContainsString($expected, $e->getMessage());
            self::assertStringContainsString('Nothing was written', $e->getMessage());
        }
    }

    public function testArgumentsTheMethodDoesNotDeclareAreLeftAlone(): void
    {
        self::assertSame(['unknown' => '1'], NamedArguments::coerce(self::method(), ['unknown' => '1']));
    }

    private static function method(): \ReflectionMethod
    {
        return new \ReflectionMethod(NamedArgumentsFixture::class, 'update');
    }
}

/**
 * Shaped like article_update: one typed parameter per column, plus extras.
 */
final class NamedArgumentsFixture
{
    /**
     * @param array<int>|null $groups
     */
    public function update(
        int $id,
        ?int $sorting = null,
        ?string $title = null,
        ?array $groups = null,
        ?bool $published = null,
        mixed $extras = null,
    ): void {
    }
}
