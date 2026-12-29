<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Block\Storefront;

use Magento\Catalog\Api\Data\CategoryInterface;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Cms\Api\Data\PageInterface;
use Magento\Cms\Block\Page as CmsPageBlock;
use Magento\Cms\Helper\Page as CmsPageHelper;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\Registry;
use Magento\Framework\View\Element\AbstractBlock;
use Magento\Framework\View\Element\Context;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class RouteMarker extends AbstractBlock
{
    public function __construct(
        Context $context,
        private readonly Registry $registry,
        private readonly StoreManagerInterface $storeManager,
        private readonly HttpResponse $response,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    protected function _toHtml(): string
    {
        $request = $this->getRequest();
        if (!$request instanceof HttpRequest || (int)$this->response->getHttpResponseCode() !== 200) {
            return '';
        }

        // Magento loads cms_page_view for the home and no-route actions as well.
        [$type, $entityId] = match ($request->getFullActionName()) {
            'catalog_product_view' => ['product', $this->getProductId()],
            'catalog_category_view' => ['category', $this->getCategoryId()],
            'cms_page_view' => ['cms', $this->getCmsPageId()],
            default => ['', 0],
        };
        if ($entityId <= 0) {
            return '';
        }

        $storeId = (int)$this->storeManager->getStore()->getId();
        if ($storeId <= 0) {
            return '';
        }

        return sprintf('<meta name="kramkit-route" content="%s:%d:%d">', $type, $storeId, $entityId);
    }

    private function getProductId(): int
    {
        $product = $this->registry->registry('current_product');
        return $product instanceof ProductInterface ? (int)$product->getId() : 0;
    }

    private function getCategoryId(): int
    {
        $category = $this->registry->registry('current_category');
        return $category instanceof CategoryInterface ? (int)$category->getId() : 0;
    }

    private function getCmsPageId(): int
    {
        $block = $this->getLayout()->getBlock('cms_page');
        $page = $block instanceof CmsPageBlock ? $block->getPage() : null;
        if (!$page instanceof PageInterface || !$page->isActive()) {
            return 0;
        }

        foreach ([CmsPageHelper::XML_PATH_HOME_PAGE, CmsPageHelper::XML_PATH_NO_ROUTE_PAGE] as $path) {
            $value = (string)$this->_scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE);
            $identifier = explode('|', $value, 2)[0];
            if ($identifier === $page->getIdentifier() || $identifier === (string)$page->getId()) {
                return 0;
            }
        }

        return (int)$page->getId();
    }
}
