<?php

declare(strict_types=1);

namespace Tests\Tests\Unit\Core\Twig;

use Forumify\Core\Twig\Extension\CoreExtension;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;
use Twig\Extra\String\StringExtension;

class CoreExtensionPrecedenceTest extends KernelTestCase
{
    public function testCoreExtensionIsRegisteredAfterTwigExtraExtensionsSoItsFiltersWin(): void
    {
        $twig = self::getContainer()->get(Environment::class);
        $positions = array_flip(array_keys($twig->getExtensions()));

        self::assertGreaterThan($positions[StringExtension::class], $positions[CoreExtension::class]);
    }
}
