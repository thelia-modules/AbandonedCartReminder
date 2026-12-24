<?php

declare(strict_types=1);

namespace AbandonedCartReminder\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TranslationCoverageTest extends TestCase
{
    /**
     * @return list<array{string}>
     */
    public static function translatedLocales(): array
    {
        return [['fr_FR'], ['de_DE']];
    }

    #[DataProvider('translatedLocales')]
    public function testEveryPhraseIsTranslated(string $locale): void
    {
        $directory = \dirname(__DIR__, 2).'/I18n/';

        self::assertFileExists($directory.$locale.'.php');
        self::assertSame([], array_diff(array_keys(require $directory.'en_US.php'), array_keys(array_filter(require $directory.$locale.'.php'))));
    }
}
