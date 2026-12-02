<?php
/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the MIT License
 * that is bundled with this package in the file LICENSE.md.
 * It is also available through the world-wide-web at this URL:
 * https://opensource.org/licenses/MIT
 *
 * @author    prestahaven.com
 * @copyright Since 2026 George van Engers
 * @license   https://opensource.org/licenses/MIT MIT License
 */

declare(strict_types=1);

namespace PrestaShopHeaven\Runtime\Kit\Tests\Integration\Upgrade;

use PHPUnit\Framework\TestCase;
use PrestaShopHeaven\Runtime\Kit\Upgrade\Upgrade;

/**
 * Upgrade::apply() as an upgrade-X.Y.Z.php script calls it: the new migrations run and the definition is synced (a key
 * that is missing gets its default, existing values stay). A module without ModuleBase is refused and logged.
 */
final class UpgradeTest extends TestCase
{
    public function testApplyRunsTheMigrationsAndSyncsTheDefinition(): void
    {
        $module = \Module::getInstanceByName(HEAVEN_FIXTURE_MODULE);
        \Configuration::deleteByName('HEAVENMONOCORE_ENABLED');
        try {
            self::assertTrue(Upgrade::apply($module, ['202611070000']));
            self::assertSame('1', (string) \Configuration::getGlobalValue('HEAVENMONOCORE_ENABLED'));
            self::assertTrue(Upgrade::apply($module));
        } finally {
            \Configuration::updateGlobalValue('HEAVENMONOCORE_ENABLED', 1);
        }
    }

    /**
     * Two upgrade scripts in one request, while PrestaShop's cache of hook ids is stale (PrestaShop 8 never empties it
     * after creating a hook, e.g. a dynamic hook that a shop without the new version did not have yet): the second
     * Upgrade::apply() must see the registration of the first instead of inserting it again (duplicate key).
     */
    public function testApplyTwiceWithAStaleHookCacheRegistersEveryHookOnce(): void
    {
        $module = \Module::getInstanceByName(HEAVEN_FIXTURE_MODULE);
        $hook = 'actionCartSave';
        $hookId = (int) \Hook::getIdByName($hook, false);
        $rows = static fn (): int => (int) \Db::getInstance()->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_
            . 'hook_module` WHERE `id_hook` = ' . $hookId . ' AND `id_module` = ' . (int) $module->id, false);
        self::assertGreaterThan(0, $rows(), 'the fixture is registered in ' . $hook);
        // Upgrade::apply() registers the hooks in every shop.
        $expected = count(\Shop::getCompleteListOfShopsID());
        \Db::getInstance()->delete('hook_module', '`id_hook` = ' . $hookId . ' AND `id_module` = ' . (int) $module->id);
        try {
            // The stale cache: the hook ids with aliases as PrestaShop cached them before the hook existed
            // (PrestaShop 8 and 9 use a different key).
            \Hook::getIdByName($hook, true, true);
            foreach (['hook_idsbynamehook_idsbyname_withalias', 'hook_idsbyname_withalias'] as $cacheId) {
                if (\Cache::isStored($cacheId)) {
                    $ids = (array) \Cache::retrieve($cacheId);
                    unset($ids[strtolower($hook)]);
                    \Cache::store($cacheId, $ids);
                }
            }
            self::assertFalse(\Hook::getIdByName($hook, true), 'the cache is stale');

            self::assertTrue(Upgrade::apply($module));
            self::assertTrue(Upgrade::apply($module));
            self::assertSame($expected, $rows(), 'one registration per shop');
        } finally {
            \Hook::getIdByName($hook, true, true);
            if ($rows() === 0) {
                $module->registerHook($hook);
            }
        }
    }

    public function testAModuleWithoutModuleBaseIsRefused(): void
    {
        $plain = new class extends \Module {
            /**
             * A module without ModuleBase.
             */
            public function __construct()
            {
                $this->name = 'heavenmonocoreplain';
            }
        };

        self::assertFalse(Upgrade::apply($plain));
    }
}
