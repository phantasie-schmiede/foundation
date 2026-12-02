<?php

declare(strict_types=1);

/*
 * This file is part of PSBits Foundation.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 */

namespace PSBits\Foundation\EventListener;

use Doctrine\DBAL\Exception as DBALException;
use Error;
use Exception as BaseException;
use InvalidArgumentException as BaseInvalidArgumentException;
use PHPUnit\Event\NoPreviousThrowableException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Exception as FrameworkException;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\InvalidArgumentException;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\IncompatibleReturnValueException;
use PSBits\Foundation\Data\ExtensionInformationInterface;
use PSBits\Foundation\Data\PluginConfiguration;
use PSBits\Foundation\Service\ExtensionInformationService;
use PSBits\Foundation\Utility\Localization\LoggingUtility;
use PSBits\Foundation\Utility\Typo3VersionUtility;
use PSBits\Qa\Testing\Support\LanguageStackSeeder;
use Psr\Container\ContainerExceptionInterface;
use ReflectionException;
use ReflectionProperty;
use TYPO3\CMS\Backend\Controller\Event\ModifyNewContentElementWizardItemsEvent;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Exception\NoSuchCacheException;
use TYPO3\CMS\Core\Cache\Frontend\VariableFrontend;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Imaging\IconRegistry;
use TYPO3\CMS\Core\TypoScript\AST\Node\ChildNode;
use TYPO3\CMS\Core\TypoScript\AST\Node\RootNode;
use TYPO3\CMS\Core\TypoScript\PageTsConfig;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

use function array_filter;
use function array_keys;
use function array_search;

class ContentElementWizardPluginRegistrationTest extends UnitTestCase
{
    use LanguageStackSeeder;

    private const string LIST_TYPE = 'poems_poem';

    protected bool            $resetSingletonInstances = true;
    private IconRegistry|null $iconRegistry            = null;

    /**
     * @throws BaseInvalidArgumentException
     * @throws Exception
     * @throws FrameworkException
     * @throws InvalidArgumentException
     * @throws NoPreviousThrowableException
     * @throws NoSuchCacheException
     * @throws ReflectionException
     */
    protected function setUp(): void
    {
        parent::setUp();

        /*
         * Prevent the missing-translation logging from looking up the extension configuration, which is not
         * available in unit tests.
         */
        (new ReflectionProperty(LoggingUtility::class, 'logMissingLanguageLabels'))->setValue(null, false);

        /*
         * The language service factory is overwritten in ext_localconf.php, which does not run in unit tests.
         * The seeder pre-seeds the singleton so translations resolve without the core factory's dependencies.
         */
        $this->seedLanguageStack();

        $this->iconRegistry                      = null;
        $GLOBALS['TCA']['tt_content']['columns'] = [];
        $this->seedPageTsConfig([]);
    }

    /**
     * @return array<string, array{array<string, string>, bool}>
     */
    public static function contentTypeRestrictions(): array
    {
        return [
            'allowed content type'                    => [['keepItems' => ' text, list, ' . self::LIST_TYPE], true],
            'empty keepItems matches the core wizard' => [['keepItems' => ''], true],
            'footer only'                             => [['keepItems' => 'psbits_footerblock'], false],
            'removed content type'                    => [['removeItems' => ' list, ' . self::LIST_TYPE], false],
            'removeItems takes precedence'            => [
                ['keepItems' => 'list,' . self::LIST_TYPE, 'removeItems' => 'list,' . self::LIST_TYPE],
                false,
            ],
            'unrelated removed content type'          => [['removeItems' => 'text'], true],
        ];
    }

    /**
     * @throws BaseException
     * @throws BaseInvalidArgumentException
     * @throws ContainerExceptionInterface
     * @throws DBALException
     * @throws Error
     * @throws Exception
     * @throws ExpectationFailedException
     * @throws FrameworkException
     * @throws InvalidArgumentException
     * @throws NoPreviousThrowableException
     */
    #[Test]
    public function addsTheVendorGroupItemWithoutAnExistingTcaItem(): void
    {
        $event = $this->createEvent([
            'plugins' => ['header' => 'Plugins'],
        ]);

        $this->createSubject(new PluginConfiguration(name: 'Poem'))($event);

        $items = $event->getWizardItems();

        self::assertArrayHasKey('psbits', $items);
        self::assertArrayHasKey('psbits_' . self::LIST_TYPE, $items);
        self::assertSame($this->getExpectedDefaultValues(), $items['psbits_' . self::LIST_TYPE]['defaultValues']);
    }

    /**
     * @throws BaseException
     * @throws BaseInvalidArgumentException
     * @throws ContainerExceptionInterface
     * @throws DBALException
     * @throws Error
     * @throws Exception
     * @throws ExpectationFailedException
     * @throws IncompatibleReturnValueException
     * @throws InvalidArgumentException
     * @throws NoPreviousThrowableException
     */
    #[Test]
    public function doesNotReintroducePluginsDeniedByBackendUserPermissions(): void
    {
        $backendUser = $this->createMock(BackendUserAuthentication::class);
        $backendUser->method('checkAuthMode')->willReturn(false);
        $GLOBALS['BE_USER']                                         = $backendUser;
        $GLOBALS['TCA']['tt_content']['columns']['CType']['config'] = [
            'authMode' => 'explicitAllow',
            'type'     => 'select',
        ];
        $event = $this->createEvent($this->getTcaDerivedItems());

        $this->createSubject(new PluginConfiguration(name: 'Poem'))($event);

        self::assertFalse($event->hasWizardItem('psbits_' . self::LIST_TYPE));
        self::assertFalse($event->hasWizardItem('psbits'));
        self::assertFalse($event->hasWizardItem('plugins_' . self::LIST_TYPE));
    }

    /**
     * @throws BaseException
     * @throws BaseInvalidArgumentException
     * @throws ContainerExceptionInterface
     * @throws DBALException
     * @throws Error
     * @throws Exception
     * @throws ExpectationFailedException
     * @throws FrameworkException
     * @throws InvalidArgumentException
     * @throws NoPreviousThrowableException
     */
    #[Test]
    public function registersTheVendorGroupHeaderOnlyOnceForMultiplePlugins(): void
    {
        $event = $this->createEvent($this->getTcaDerivedItems());

        $this->createSubject(
            new PluginConfiguration(name: 'Poem'),
            new PluginConfiguration(name: 'PoemOfTheDay')
        )($event);

        $keys = array_keys($event->getWizardItems());

        self::assertCount(1, array_filter($keys, static fn(string $key): bool => 'psbits' === $key));
        self::assertArrayHasKey('psbits_poems_poem', $event->getWizardItems());
        self::assertArrayHasKey('psbits_poems_poemoftheday', $event->getWizardItems());
        self::assertLessThan(
            (int)array_search('psbits_poems_poemoftheday', $keys, true),
            (int)array_search('psbits_poems_poem', $keys, true)
        );
    }

    /**
     * @throws BaseException
     * @throws BaseInvalidArgumentException
     * @throws ContainerExceptionInterface
     * @throws DBALException
     * @throws Error
     * @throws Exception
     * @throws FrameworkException
     * @throws InvalidArgumentException
     * @throws NoPreviousThrowableException
     */
    #[Test]
    public function removesTheTcaDerivedItemWhenThePluginIsExcluded(): void
    {
        $event = $this->createEvent($this->getTcaDerivedItems());

        $this->createSubject(new PluginConfiguration(name: 'Poem', addToElementWizard: false))($event);

        $items = $event->getWizardItems();

        self::assertArrayNotHasKey('plugins_' . self::LIST_TYPE, $items);
        self::assertArrayNotHasKey('psbits', $items);
        self::assertArrayNotHasKey('psbits_' . self::LIST_TYPE, $items);
    }

    /**
     * @throws BaseException
     * @throws BaseInvalidArgumentException
     * @throws ContainerExceptionInterface
     * @throws DBALException
     * @throws Error
     * @throws Exception
     * @throws ExpectationFailedException
     * @throws FrameworkException
     * @throws InvalidArgumentException
     * @throws NoPreviousThrowableException
     */
    #[Test]
    public function replacesTheTcaDerivedItemWithTheVendorGroupItem(): void
    {
        $event = $this->createEvent($this->getTcaDerivedItems());

        $this->createSubject(new PluginConfiguration(name: 'Poem'))($event);

        $items = $event->getWizardItems();

        self::assertArrayNotHasKey('plugins_' . self::LIST_TYPE, $items);
        self::assertArrayHasKey('psbits', $items);
        self::assertSame('', $items['psbits']['header']);

        $item = $items['psbits_' . self::LIST_TYPE];
        self::assertSame($this->getExpectedDefaultValues(), $item['defaultValues']);
        self::assertSame('Poem', $item['title']);
        self::assertSame('', $item['description']);
        self::assertSame('content-plugin', $item['iconIdentifier']);
    }

    /**
     * @param array<string, string> $configuration
     * @throws BaseException
     * @throws BaseInvalidArgumentException
     * @throws ContainerExceptionInterface
     * @throws DBALException
     * @throws Error
     * @throws Exception
     * @throws ExpectationFailedException
     * @throws FrameworkException
     * @throws InvalidArgumentException
     * @throws NoPreviousThrowableException
     * @throws NoSuchCacheException
     */
    #[DataProvider('contentTypeRestrictions')]
    #[Test]
    public function respectsContentTypeRestrictions(array $configuration, bool $expected): void
    {
        $this->seedPageTsConfig($configuration);
        $event = $this->createEvent($this->getTcaDerivedItems());

        $this->createSubject(new PluginConfiguration(name: 'Poem'))($event);

        self::assertSame($expected, $event->hasWizardItem('psbits_' . self::LIST_TYPE));
        self::assertSame($expected, $event->hasWizardItem('psbits'));
        self::assertFalse($event->hasWizardItem('plugins_' . self::LIST_TYPE));
    }

    /**
     * @throws BaseException
     * @throws BaseInvalidArgumentException
     * @throws ContainerExceptionInterface
     * @throws DBALException
     * @throws Error
     * @throws Exception
     * @throws ExpectationFailedException
     * @throws FrameworkException
     * @throws InvalidArgumentException
     * @throws NoPreviousThrowableException
     */
    #[Test]
    public function usesTheConfiguredGroupAndIcon(): void
    {
        $this->iconRegistry = $this->createMock(IconRegistry::class);
        $this->iconRegistry->method('isRegistered')
            ->willReturnCallback(static fn(string $identifier): bool => 'poems-poem' === $identifier);

        $event = $this->createEvent($this->getTcaDerivedItems());

        $this->createSubject(
            new PluginConfiguration(
                name: 'Poem',
                group: 'custom',
                iconIdentifier: 'poems-poem'
            )
        )($event);

        $items = $event->getWizardItems();

        self::assertArrayNotHasKey('plugins_' . self::LIST_TYPE, $items);
        self::assertArrayHasKey('custom', $items);
        self::assertSame('poems-poem', $items['custom_' . self::LIST_TYPE]['iconIdentifier']);
    }

    /**
     * @param array<string, array<string, mixed>> $wizardItems
     * @throws BaseInvalidArgumentException
     */
    private function createEvent(array $wizardItems): ModifyNewContentElementWizardItemsEvent
    {
        return new ModifyNewContentElementWizardItemsEvent(
            $wizardItems,
            ['uid' => 42],
            null,
            0,
            0,
            new ServerRequest()
        );
    }

    /**
     * @throws Exception
     * @throws IncompatibleReturnValueException
     * @throws InvalidArgumentException
     * @throws NoPreviousThrowableException
     */
    private function createExtensionInformation(PluginConfiguration ...$plugins): ExtensionInformationInterface
    {
        $extensionInformation = $this->createMock(ExtensionInformationInterface::class);
        $extensionInformation->method('getPlugins')
            ->willReturn($plugins);
        $extensionInformation->method('getExtensionKey')
            ->willReturn('poems');
        $extensionInformation->method('getExtensionName')
            ->willReturn('Poems');
        $extensionInformation->method('getVendorName')
            ->willReturn('PSBits');

        return $extensionInformation;
    }

    /**
     * @throws Exception
     * @throws IncompatibleReturnValueException
     * @throws InvalidArgumentException
     * @throws NoPreviousThrowableException
     */
    private function createSubject(PluginConfiguration ...$plugins): ContentElementWizardPluginRegistration
    {
        $extensionInformationService = $this->createMock(ExtensionInformationService::class);
        $extensionInformationService->method('getAllExtensionInformation')
            ->willReturn([
                $this->createExtensionInformation(...$plugins),
            ]);

        if (null === $this->iconRegistry) {
            $this->iconRegistry = $this->createMock(IconRegistry::class);
            $this->iconRegistry->method('isRegistered')
                ->willReturn(false);
        }

        return new ContentElementWizardPluginRegistration($extensionInformationService, $this->iconRegistry);
    }

    /**
     * @return array<string, string>
     */
    private function getExpectedDefaultValues(): array
    {
        /*
         * On v14, plugins are registered as their own content type instead of list_type subtypes.
         */
        if (Typo3VersionUtility::isAtLeast('14.0')) {
            return ['CType' => self::LIST_TYPE];
        }

        return [
            'CType'     => 'list',
            'list_type' => self::LIST_TYPE,
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function getTcaDerivedItems(): array
    {
        return [
            'plugins'                    => [
                'header' => 'Plugins',
            ],
            'plugins_poems_other'        => [
                'defaultValues'  => ['CType' => 'list', 'list_type' => 'poems_other'],
                'description'    => '',
                'iconIdentifier' => 'content-plugin',
                'title'          => 'Other Plugin',
            ],
            'plugins_' . self::LIST_TYPE => [
                'title'          => 'TCA Label',
                'description'    => '',
                'iconIdentifier' => 'content-plugin',
                'defaultValues'  => $this->getExpectedDefaultValues(),
            ],
        ];
    }

    /**
     * @param array<string, string> $configuration
     * @throws BaseInvalidArgumentException
     * @throws Exception
     * @throws FrameworkException
     * @throws IncompatibleReturnValueException
     * @throws InvalidArgumentException
     * @throws NoPreviousThrowableException
     * @throws NoSuchCacheException
     */
    private function seedPageTsConfig(array $configuration): void
    {
        $root    = new RootNode();
        $table   = new ChildNode('tt_content');
        $field   = new ChildNode('CType');
        $tceForm = new ChildNode('TCEFORM');

        foreach ($configuration as $key => $value) {
            $node = new ChildNode($key);
            $node->setValue($value);
            $field->addChild($node);
        }

        $table->addChild($field);
        $tceForm->addChild($table);
        $root->addChild($tceForm);
        $pageTsConfig  = new PageTsConfig($root, []);
        $languageCache = GeneralUtility::makeInstance(CacheManager::class)->getCache('runtime');
        $cache         = $this->createMock(VariableFrontend::class);
        $cache->method('get')->willReturnCallback(static fn(string $key): mixed => match ($key) {
            'pageTsConfig-pid-to-hash-42'      => 'test',
            'pageTsConfig-hash-to-object-test' => $pageTsConfig,
            default                            => $languageCache->get($key),
        });
        $cacheManager = $this->createMock(CacheManager::class);
        $cacheManager->method('getCache')->with('runtime')->willReturn($cache);
        GeneralUtility::setSingletonInstance(CacheManager::class, $cacheManager);
    }
}
