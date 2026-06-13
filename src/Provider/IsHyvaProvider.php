<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\StoreManagerInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Traits\DeferredAssertTrait;

class IsHyvaProvider
{
    use DeferredAssertTrait;

    private const THEME_CONFIG_PATH = 'design/theme/theme_id';
    private const MAX_PARENT_DEPTH = 32;

    /**
     * @var ResourceConnection
     */
    private $resourceConnection;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    public function __construct(
        ResourceConnection $resourceConnection,
        StoreManagerInterface $storeManager,
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->storeManager = $storeManager;
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            $this->isCollect(),
            'Should only be used when collect'
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found
    }

    /**
     * @param int $storeId
     *
     * @return bool
     */
    public function provide($storeId)
    {
        $themeId = $this->getActiveThemeId($storeId);
        if (!$themeId) {
            return false;
        }

        $seenThemeIds = [];
        for ($depth = 0; $depth < self::MAX_PARENT_DEPTH; $depth++) {
            if (isset($seenThemeIds[$themeId])) {
                return false;
            }
            $seenThemeIds[$themeId] = true;

            $theme = $this->getTheme($themeId);
            if (!$theme) {
                return false;
            }

            if ($this->isHyvaThemePath($theme['theme_path'])) {
                return true;
            }

            if (!$theme['parent_id']) {
                return false;
            }

            $themeId = (int) $theme['parent_id'];
        }

        return false;
    }

    /**
     * @param int $storeId
     *
     * @return int|null
     */
    private function getActiveThemeId($storeId)
    {
        $connection = $this->resourceConnection->getConnection();
        $store = $this->storeManager->getStore($storeId);
        $websiteId = (int) $store->getWebsiteId();
        $tableName = $this->resourceConnection->getTableName('core_config_data');

        $themeId = $connection->fetchOne(
            sprintf(
                "SELECT value
                FROM %s
                WHERE path = :path
                    AND (
                        (scope = 'stores' AND scope_id = :store_id)
                        OR (scope = 'websites' AND scope_id = :website_id)
                        OR (scope = 'default' AND scope_id = 0)
                    )
                ORDER BY CASE scope WHEN 'stores' THEN 0 WHEN 'websites' THEN 1 ELSE 2 END
                LIMIT 1",
                $connection->quoteIdentifier($tableName)
            ),
            [
                ':path' => self::THEME_CONFIG_PATH,
                ':store_id' => (int) $storeId,
                ':website_id' => $websiteId,
            ]
        );
        if (!$themeId) {
            return null;
        }

        return (int) $themeId;
    }

    /**
     * @param int $themeId
     *
     * @return array|null
     */
    private function getTheme($themeId)
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from(
                $this->resourceConnection->getTableName('theme'),
                ['theme_id', 'parent_id', 'theme_path']
            )
            ->where('theme_id = ?', (int) $themeId)
            ->limit(1);

        $theme = $connection->fetchRow((string) $select);

        return $theme ?: null;
    }

    /**
     * @param string $themePath
     *
     * @return bool
     */
    private function isHyvaThemePath($themePath)
    {
        return 0 === strpos(strtolower(trim($themePath)), 'hyva/');
    }
}
