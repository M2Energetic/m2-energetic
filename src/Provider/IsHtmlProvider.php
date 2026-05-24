<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

use PCODE\M2Energetic\Traits\DeferredAssertTrait;
use PCODE\M2Energetic\Model\Registry;

class IsHtmlProvider
{
    use DeferredAssertTrait;

    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    public function __construct(
        Registry $registry,
        ConfigProvider $configProvider
    ) {
        $this->energeticRegistry = $registry;
        $this->energeticConfigProvider = $configProvider;

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            $this->isCollect(),
            'Should only be used when collect'
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found
    }

    /**
     * @param string $value
     *
     * @return bool
     */
    public function provide($value)
    {
        if (strpos($value, '<') === false || strpos($value, '>') === false) {
            return false;
        }

        $tags = 'a|abbr|address|area|article|aside|audio|b|base|bdi|bdo|blockquote|body|br|button|canvas'
            . '|caption|cite|code|col|colgroup|data|datalist|dd|del|details|dfn|dialog|div|dl|dt|em|embed'
            . '|fieldset|figcaption|figure|footer|form|h[1-6]|head|header|hr|html|i|iframe|img|input|ins'
            . '|kbd|label|legend|li|link|main|map|mark|meta|meter|nav|noscript|object|ol|optgroup|option'
            . '|output|p|picture|pre|progress|q|rp|rt|ruby|s|samp|script|section|select|slot|small|source'
            . '|span|strong|style|sub|summary|sup|svg|table|tbody|td|template|textarea|tfoot|th|thead|time'
            . '|title|tr|track|u|ul|var|video|wbr';

        return (bool) preg_match('/<\s*\/?(?:' . $tags . ')(?:\s[^<>]*)?\/?\s*>/i', $value);
    }
}
