<?php

declare(strict_types=1);

namespace MageOS\RMA\Service;

use IntlDateFormatter;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Sales\Model\Order\Item as OrderItem;
use Magento\Sales\Model\ResourceModel\Order\Collection;
use Magento\Store\Model\ScopeInterface;
use MageOS\RMA\Helper\ModuleConfig;
use MageOS\RMA\Model\ResourceModel\Item\CollectionFactory as RmaItemCollectionFactory;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderItemInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Framework\Exception\NoSuchEntityException;

class OrderEligibility
{
    /**
     * Product types treated as virtual when the order item has no `is_virtual` flag
     */
    const VIRTUAL_PRODUCT_TYPES = ['virtual', 'downloadable'];
    /**
     * @deprecated Use isVirtualItem(): it reads the order item's `is_virtual` flag, which also covers
     *     configurable and bundle lines without a physical part, and falls back to VIRTUAL_PRODUCT_TYPES
     */
    const EXCLUDED_PRODUCT_TYPES = self::VIRTUAL_PRODUCT_TYPES;
    const TABLE_ORDER_ITEM = 'sales_order_item';
    const TABLE_SHIPMENT = 'sales_shipment';
    const TABLE_SHIPMENT_ITEM = 'sales_shipment_item';
    const KEY_QTY = 'qty';
    const KEY_QTY_SHIPPED = 'qty_shipped';
    const KEY_SHIPPED_AT = 'shipped_at';
    const DATE_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param ModuleConfig $moduleConfig
     * @param RmaItemCollectionFactory $rmaItemCollectionFactory
     * @param OrderCollectionFactory $orderCollectionFactory
     * @param OrderRepositoryInterface $orderRepository
     * @param TimezoneInterface $timezone
     * @param StoreManagerInterface $storeManager
     * @param ResourceConnection $resourceConnection
     */
    public function __construct(
        protected readonly ModuleConfig $moduleConfig,
        protected readonly RmaItemCollectionFactory $rmaItemCollectionFactory,
        protected readonly OrderCollectionFactory $orderCollectionFactory,
        protected readonly OrderRepositoryInterface $orderRepository,
        protected readonly TimezoneInterface $timezone,
        protected readonly StoreManagerInterface $storeManager,
        protected readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param OrderInterface $order
     * @return bool
     */
    public function isOrderEligible(OrderInterface $order): bool
    {
        $storeId = (int)$order->getStoreId();

        if (!$this->moduleConfig->isEnabled($storeId)) {
            return false;
        }

        $allowedStatuses = $this->moduleConfig->getAllowedOrderStatuses($storeId);
        if (!in_array($order->getStatus(), $allowedStatuses, true)) {
            return false;
        }

        return in_array(true, array_column($this->getEligibleItems($order), 'is_eligible'), true);
    }

    /**
     * @param OrderInterface $order
     * @return array
     */
    public function getEligibleItems(OrderInterface $order): array
    {
        $orderId = (int)$order->getEntityId();
        $storeId = (int)$order->getStoreId();
        $alreadyRequested = $this->getAlreadyRequestedQty($orderId);
        $returnPeriod = $this->moduleConfig->getReturnPeriod($storeId);
        $allowVirtual = $this->moduleConfig->isVirtualWithdrawalAllowed($storeId);
        $cutoffDate = $returnPeriod > 0 ? $this->getCutoffDate($returnPeriod) : null;
        $expiredShipments = $cutoffDate !== null
            ? $this->getExpiredShipments($orderId, $cutoffDate)
            : [];
        $orderCreatedAt = (string)$order->getCreatedAt();
        $isOrderExpired = $cutoffDate !== null && $orderCreatedAt !== '' && $orderCreatedAt < $cutoffDate;
        $isOrderVirtual = (bool)$order->getIsVirtual();

        $items = [];
        foreach ($order->getItems() as $orderItem) {
            if ($orderItem->getParentItemId()) {
                continue;
            }

            $isVirtual = $this->isVirtualItem($orderItem, $isOrderVirtual);
            if ($isVirtual && !$allowVirtual) {
                continue;
            }

            $orderItemId = (int)$orderItem->getItemId();
            // Stored precision until the end: a decimal quantity (0.5 refunded) must not round up the whole units left
            $qtyOrdered = (float)$orderItem->getQtyOrdered();
            $qtyCanceled = (float)$orderItem->getQtyCanceled();
            $qtyRefunded = (float)$orderItem->getQtyRefunded();
            $qtyAlreadyRequested = $alreadyRequested[$orderItemId] ?? 0;
            $qtyReturnable = $qtyOrdered - $qtyCanceled - $qtyAlreadyRequested;

            if ($qtyReturnable <= 0) {
                continue;
            }

            if ($isVirtual) {
                // Never shipped: the whole quantity not refunded is returnable until the period from the order date ends
                $qtyAvailable = $this->toWholeUnits(min($qtyReturnable, $qtyOrdered - $qtyCanceled - $qtyRefunded));
                $expiredAt = $qtyAvailable > 0 && $isOrderExpired ? $orderCreatedAt : null;
                if ($expiredAt !== null) {
                    $qtyAvailable = 0;
                }
            } else {
                $shipment = $this->getItemExpiredShipment($orderItem, $expiredShipments);
                $qtyShipped = $shipment[self::KEY_QTY_SHIPPED];
                $qtyNotShipped = max(0, $qtyOrdered - $qtyCanceled - $qtyRefunded - $qtyShipped);
                $qtyWithinPeriod = $qtyNotShipped + max(0, $qtyShipped - $shipment[self::KEY_QTY]);
                $qtyAvailable = $this->toWholeUnits(min($qtyReturnable, $qtyWithinPeriod));
                $expiredAt = $shipment[self::KEY_SHIPPED_AT];
            }
            $disabledReason = '';

            if ($qtyAvailable === 0) {
                if ($expiredAt === null) {
                    continue;
                }

                $disabledReason = (string)__(
                    'Return period expired on %1',
                    $this->formatExpiryDate($expiredAt, $returnPeriod, $storeId)
                );
            }

            $items[] = [
                'order_item_id' => $orderItemId,
                'name' => $orderItem->getName(),
                'sku' => $orderItem->getSku(),
                'qty_ordered' => (int)$qtyOrdered,
                'qty_already_requested' => $qtyAlreadyRequested,
                'qty_available' => $qtyAvailable,
                'is_eligible' => $qtyAvailable > 0,
                'disabled_reason' => $disabledReason,
            ];
        }

        return $items;
    }

    /**
     * @param int $customerId
     * @param int $storeId
     * @return Collection
     * @throws NoSuchEntityException
     */
    public function getCustomerEligibleOrders(int $customerId, int $storeId): Collection
    {
        $allowedStatuses = $this->moduleConfig->getAllowedOrderStatuses($storeId);
        $returnPeriod = $this->moduleConfig->getReturnPeriod($storeId);

        $storeIds = $this->getStoreIdsForWebsite($storeId);

        $collection = $this->orderCollectionFactory->create();
        $collection->addFieldToFilter('customer_id', $customerId);
        $collection->addFieldToFilter('store_id', ['in' => $storeIds]);

        if (!empty($allowedStatuses)) {
            $collection->addFieldToFilter('status', ['in' => $allowedStatuses]);
        }

        if ($returnPeriod > 0) {
            $cutoffDate = $this->getCutoffDate($returnPeriod);
            $connection = $collection->getConnection();
            $unshippedItems = $connection->select()
                ->from(['soi' => $collection->getTable(self::TABLE_ORDER_ITEM)], [new Expression('1')])
                ->where('soi.order_id = main_table.entity_id')
                ->where('soi.parent_item_id IS NULL')
                ->where('COALESCE(soi.is_virtual, NULLIF(main_table.is_virtual, 0), soi.product_type IN (?), 0) = 0', self::VIRTUAL_PRODUCT_TYPES)
                ->where('soi.qty_ordered - soi.qty_canceled - soi.qty_refunded > soi.qty_shipped');
            $recentShipments = $connection->select()
                ->from(['ss' => $collection->getTable(self::TABLE_SHIPMENT)], [new Expression('1')])
                ->where('ss.order_id = main_table.entity_id')
                ->where('ss.created_at >= ?', $cutoffDate);
            $conditions = [sprintf('EXISTS (%s)', $unshippedItems), sprintf('EXISTS (%s)', $recentShipments)];
            if ($this->moduleConfig->isVirtualWithdrawalAllowed($storeId)) {
                $recentVirtualItems = $connection->select()
                    ->from(['svi' => $collection->getTable(self::TABLE_ORDER_ITEM)], [new Expression('1')])
                    ->where('svi.order_id = main_table.entity_id')
                    ->where('svi.parent_item_id IS NULL')
                    ->where('COALESCE(svi.is_virtual, NULLIF(main_table.is_virtual, 0), svi.product_type IN (?), 0) = 1', self::VIRTUAL_PRODUCT_TYPES)
                    ->where('svi.qty_ordered - svi.qty_canceled - svi.qty_refunded > 0')
                    ->where('main_table.created_at >= ?', $cutoffDate);
                $conditions[] = sprintf('EXISTS (%s)', $recentVirtualItems);
            }
            $collection->getSelect()->where(implode(' OR ', $conditions));
        }
        $collection->setOrder('created_at', 'desc');

        return $collection;
    }

    /**
     * @param int $returnPeriod
     * @return string
     */
    protected function getCutoffDate(int $returnPeriod): string
    {
        return gmdate(self::DATE_FORMAT, strtotime("-{$returnPeriod} days"));
    }

    /**
     * @param int $orderId
     * @param string $cutoffDate
     * @return array
     */
    protected function getExpiredShipments(int $orderId, string $cutoffDate): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from(
                ['ssi' => $this->resourceConnection->getTableName(self::TABLE_SHIPMENT_ITEM)],
                [
                    'order_item_id',
                    self::KEY_QTY => new Expression('SUM(ssi.qty)'),
                    self::KEY_SHIPPED_AT => new Expression('MAX(ss.created_at)'),
                ]
            )
            ->join(
                ['ss' => $this->resourceConnection->getTableName(self::TABLE_SHIPMENT)],
                'ss.entity_id = ssi.parent_id',
                []
            )
            ->where('ss.order_id = ?', $orderId)
            ->where('ss.created_at < ?', $cutoffDate)
            ->group('ssi.order_item_id');

        $result = [];
        foreach ($connection->fetchAll($select) as $row) {
            $result[(int)$row['order_item_id']] = [
                self::KEY_QTY => (float)$row[self::KEY_QTY],
                self::KEY_SHIPPED_AT => $row[self::KEY_SHIPPED_AT],
            ];
        }

        return $result;
    }

    /**
     * A line without a physical part: the order item's `is_virtual` flag; when the flag is missing, a virtual
     * order, then the product type. Multishipping leaves the flag empty on every item of its virtual (billing
     * address) order: Quote\Address\Item::importQuoteItem() does not copy it, also for configurable and bundle
     * parents, whose type alone does not tell.
     *
     * @param OrderItemInterface $orderItem
     * @param bool $isOrderVirtual the order has no physical item (`sales_order.is_virtual`)
     * @return bool
     */
    protected function isVirtualItem(OrderItemInterface $orderItem, bool $isOrderVirtual = false): bool
    {
        $isVirtual = $orderItem->getIsVirtual();
        if ($isVirtual !== null && $isVirtual !== '') {
            return (bool)$isVirtual;
        }

        return $isOrderVirtual || in_array($orderItem->getProductType(), self::VIRTUAL_PRODUCT_TYPES, true);
    }

    /**
     * Whole units for the integer RMA quantity, from a quantity at stored (decimal) precision
     *
     * @param float $qty
     * @return int
     */
    protected function toWholeUnits(float $qty): int
    {
        return max(0, (int)floor(round($qty, 4)));
    }

    /**
     * @param OrderItemInterface $orderItem
     * @param array $expiredShipments
     * @return array
     */
    protected function getItemExpiredShipment(OrderItemInterface $orderItem, array $expiredShipments): array
    {
        $result = [self::KEY_QTY_SHIPPED => 0, self::KEY_QTY => 0, self::KEY_SHIPPED_AT => null];

        $children = $orderItem instanceof OrderItem && $orderItem->isShipSeparately()
            ? $orderItem->getChildrenItems()
            : [];

        if (!$children) {
            $result[self::KEY_QTY_SHIPPED] = (int)$orderItem->getQtyShipped();
            $shipment = $expiredShipments[(int)$orderItem->getItemId()] ?? null;
            if ($shipment) {
                $result[self::KEY_QTY] = (int)$shipment[self::KEY_QTY];
                $result[self::KEY_SHIPPED_AT] = $shipment[self::KEY_SHIPPED_AT];
            }

            return $result;
        }

        $parentQtyOrdered = (float)$orderItem->getQtyOrdered();
        $parentShippedQty = null;
        $parentExpiredQty = null;
        foreach ($children as $child) {
            // A virtual component never ships: it must not hold the parent unit back from expiring
            if ($this->isVirtualItem($child)) {
                continue;
            }

            $ratio = (float)$child->getQtyOrdered() / $parentQtyOrdered;
            if ($ratio <= 0) {
                continue;
            }

            $shipment = $expiredShipments[(int)$child->getItemId()] ?? null;
            $childShippedQty = (int)floor((float)$child->getQtyShipped() / $ratio);
            $childExpiredQty = (int)floor(($shipment[self::KEY_QTY] ?? 0) / $ratio);
            $parentShippedQty = min($parentShippedQty ?? $childShippedQty, $childShippedQty);
            $parentExpiredQty = min($parentExpiredQty ?? $childExpiredQty, $childExpiredQty);

            if ($shipment && ($result[self::KEY_SHIPPED_AT] === null
                || $shipment[self::KEY_SHIPPED_AT] > $result[self::KEY_SHIPPED_AT])
            ) {
                $result[self::KEY_SHIPPED_AT] = $shipment[self::KEY_SHIPPED_AT];
            }
        }
        $result[self::KEY_QTY_SHIPPED] = $parentShippedQty ?? 0;
        $result[self::KEY_QTY] = $parentExpiredQty ?? 0;

        return $result;
    }

    /**
     * @param string $shippedAt shipment date, or order date for virtual and downloadable items
     * @param int $returnPeriod
     * @param int $storeId
     * @return string
     */
    protected function formatExpiryDate(string $shippedAt, int $returnPeriod, int $storeId): string
    {
        return $this->timezone->formatDateTime(
            gmdate(self::DATE_FORMAT, strtotime("{$shippedAt} UTC +{$returnPeriod} days")),
            IntlDateFormatter::MEDIUM,
            IntlDateFormatter::NONE,
            null,
            $this->timezone->getConfigTimezone(ScopeInterface::SCOPE_STORE, $storeId)
        );
    }

    /**
     * @param int $storeId
     * @return int[]
     * @throws NoSuchEntityException
     */
    protected function getStoreIdsForWebsite(int $storeId): array
    {
        $store = $this->storeManager->getStore($storeId);
        $websiteId = (int)$store->getWebsiteId();
        $storeIds = array_map(
            fn($s) => (int)$s->getId(),
            array_filter(
                $this->storeManager->getStores(),
                fn($s) => (int)$s->getWebsiteId() === $websiteId
            )
        );

        return $storeIds ?: [$storeId];
    }

    /**
     * @param int $orderId
     * @return array
     */
    public function getAlreadyRequestedQty(int $orderId): array
    {
        $collection = $this->rmaItemCollectionFactory->create();

        $collection->getSelect()->join(
            ['rma' => $collection->getTable('rma_entity')],
            'main_table.rma_id = rma.entity_id',
            []
        )->where('rma.order_id = ?', $orderId);

        $result = [];
        foreach ($collection as $item) {
            $orderItemId = (int)$item->getData('order_item_id');
            $qty = (int)$item->getData('qty_requested');
            $result[$orderItemId] = ($result[$orderItemId] ?? 0) + $qty;
        }

        return $result;
    }
}
