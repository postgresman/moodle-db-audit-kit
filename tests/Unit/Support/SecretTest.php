<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Unit\Support;

use LogicException;
use MoodleDbAuditKit\Tests\Fixtures\ConfigurationFixture;
use PHPUnit\Framework\TestCase;

final class SecretTest extends TestCase
{
    public function testIsMaskedWhenItsOwnerIsDumpedOrEncoded(): void
    {
        $configuration = ConfigurationFixture::database();

        ob_start();
        var_dump($configuration);
        $dump = (string) ob_get_clean();

        self::assertStringNotContainsString(ConfigurationFixture::PASSWORD, $dump);
        self::assertStringNotContainsString(ConfigurationFixture::PASSWORD, print_r($configuration, true));
        self::assertStringNotContainsString(
            ConfigurationFixture::PASSWORD,
            json_encode($configuration, JSON_THROW_ON_ERROR),
        );
    }

    public function testCannotBeSerialized(): void
    {
        $this->expectException(LogicException::class);

        serialize(ConfigurationFixture::database());
    }
}
