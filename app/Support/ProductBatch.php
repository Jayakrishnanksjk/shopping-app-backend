<?php

namespace App\Support;

use App\Enums\PaymentStatus;
use App\Helpers\Helpers;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use WeakMap;
use WeakReference;

/**
 * Looks up product extras (order totals, related products, reviews) for a whole
 * list at once instead of running the same queries for every product in it.
 *
 * Products remember the list they were loaded with. The first one that needs an
 * extra fetches it for all of them.
 */
class ProductBatch
{
    private static ?WeakMap $batches = null;

    /** Product ids in this list */
    private array $ids = [];

    /** @var WeakReference<Product>[] */
    private array $products = [];

    private array $results = [];

    /** @param iterable $models Products that were just loaded together */
    public static function register(iterable $models): void
    {
        self::$batches ??= new WeakMap();
        $batch = new self();

        foreach ($models as $model) {
            // The first list counts: relations regroup the same products into smaller ones
            if ($model instanceof Product && $model->exists && !isset(self::$batches[$model])) {
                self::$batches[$model] = $batch;
                $batch->ids[] = $model->getKey();
                $batch->products[] = WeakReference::create($model);
            }
        }
    }

    public static function for(Product $product): self
    {
        if (!isset(self::$batches[$product])) {
            self::register([$product]);
        }

        // A product that isn't saved yet has no list and nothing to look up
        return self::$batches[$product] ?? new self();
    }

    public function orderCount(Product $product, $filterBy): int
    {
        return (int) ($this->orderTotals($filterBy)[$product->getKey()]->orders_count ?? 0);
    }

    public function orderAmount(Product $product, $filterBy): float
    {
        return (float) ($this->orderTotals($filterBy)[$product->getKey()]->order_amount ?? 0);
    }

    public function relatedIds(Product $product): array
    {
        return $this->linkedIds('related_products', 'related_product_id')[$product->getKey()] ?? [];
    }

    public function crossSellIds(Product $product): array
    {
        return $this->linkedIds('cross_sell_products', 'cross_sell_product_id')[$product->getKey()] ?? [];
    }

    /** Fills the "reviews" relation of every product in the list */
    public function loadReviews(): void
    {
        $products = array_filter(array_map(fn ($reference) => $reference->get(), $this->products));
        (new Collection(array_values($products)))->loadMissing('reviews');
    }

    /** Paid orders per product. An order counts once, even with several lines of the same product. */
    private function orderTotals($filterBy): array
    {
        return $this->results['orders:' . $filterBy] ??= $this->ids ? $this->queryOrderTotals($filterBy) : [];
    }

    private function queryOrderTotals($filterBy): array
    {
        $lines = DB::table('order_products')
            ->join('products', 'products.id', '=', 'order_products.product_id')
            ->whereNull('products.deleted_at')
            ->whereIn('order_products.product_id', $this->ids)
            ->distinct()
            ->select('order_products.order_id', 'order_products.product_id');

        $orders = Helpers::getFilterBy(
            Order::whereNull('deleted_at')->where('payment_status', PaymentStatus::COMPLETED),
            $filterBy
        )->toBase()->select('id', 'total');

        return DB::query()->fromSub($lines, 'line')
            ->joinSub($orders, 'paid', 'paid.id', '=', 'line.order_id')
            ->groupBy('line.product_id')
            ->selectRaw('line.product_id, count(*) as orders_count, sum(paid.total) as order_amount')
            ->get()->keyBy('product_id')->all();
    }

    private function linkedIds(string $table, string $ownerKey): array
    {
        return $this->results[$table] ??= $this->ids
            ? DB::table($table)
                ->join('products', 'products.id', '=', "{$table}.product_id")
                ->whereNull('products.deleted_at')
                ->whereIn("{$table}.{$ownerKey}", $this->ids)
                ->orderBy("{$table}.id")
                ->get(["{$table}.{$ownerKey} as owner_id", 'products.id'])
                ->groupBy('owner_id')
                ->map(fn ($rows) => $rows->pluck('id')->all())->all()
            : [];
    }
}
