<?php

namespace App\Modules\Store\Mcp;

use App\Modules\Store\Models\Category;
use App\Modules\Store\Models\Order;
use App\Modules\Store\Models\OrderItem;
use App\Modules\Store\Models\Product;
use App\Modules\Store\Models\ProductOption;
use App\Support\Mcp\StaffMcpRevision;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** Minimized, bounded staff-facing catalog and order views. */
final class StoreMcpQueries
{
    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    public function categories(array $data): array
    {
        $p = Category::query()->when(isset($data['search']), fn ($q) => $q->where('name', 'like', '%'.$data['search'].'%'))
            ->orderBy('sort_order')->orderBy('id')->paginate((int) ($data['per_page'] ?? 20), ['*'], page: (int) ($data['page'] ?? 1));

        return $this->page($p, fn (Category $category): array => [...$category->only(['id', 'slug', 'name', 'short_name', 'description', 'is_active', 'sort_order']), 'revision' => StaffMcpRevision::of($category->getRawOriginal())]);
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    public function products(array $data): array
    {
        $p = Product::query()->when(isset($data['search']), fn ($q) => $q->where(fn ($inner) => $inner->where('name', 'like', '%'.$data['search'].'%')->orWhere('slug', 'like', '%'.$data['search'].'%')))
            ->when(isset($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->when(isset($data['category_id']), fn ($q) => $q->where('category_id', $data['category_id']))
            ->orderBy('sort_order')->orderBy('id')->paginate((int) ($data['per_page'] ?? 20), ['*'], page: (int) ($data['page'] ?? 1));

        return $this->page($p, fn (Product $product): array => [...$product->only(['id', 'slug', 'name', 'category_id', 'status', 'is_featured', 'sort_order']), 'revision' => StaffMcpRevision::of($product->getRawOriginal())]);
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>|null
     */
    public function product(array $data): ?array
    {
        $product = Product::query()->with(['options.reservationItems' => fn ($q) => $q->whereHas('reservation', fn ($r) => $r->where('status', 'pending')->where('expires_at', '>', now()))])->where('slug', $data['slug'])->first();
        if ($product === null) {
            return null;
        }

        return [...$product->only(['id', 'slug', 'name', 'category_id', 'description', 'source_name', 'author_name', 'display_tag', 'allergens', 'status', 'sort_order', 'is_featured', 'featured_sort_order']),
            'revision' => StaffMcpRevision::of($product->getRawOriginal()),
            'options' => $product->options->map(fn (ProductOption $o): array => $this->option($o))->values()->all()];
    }

    /** @return array<string,mixed> */
    private function option(ProductOption $option): array
    {
        return [...$option->only(['id', 'product_id', 'name', 'sku', 'price_baisa', 'member_price_baisa', 'currency', 'is_default', 'is_available', 'tracks_inventory', 'stock_on_hand']),
            'revision' => StaffMcpRevision::of($option->getRawOriginal()),
            'reserved_quantity' => $option->reservedQuantity(), 'available_quantity' => $option->availableQuantity()];
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    public function orders(array $data): array
    {
        $query = $this->orderQuery($data);
        $p = $query->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 20), ['id', 'reference', 'status', 'payment_method', 'pickup_type', 'pickup_at', 'paid_at', 'total_baisa', 'currency', 'created_at'], page: (int) ($data['page'] ?? 1));

        return $this->page($p, fn (Order $order): array => $this->order($order));
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>|null
     */
    public function orderDetails(array $data): ?array
    {
        $order = Order::query()->with('items')->where('reference', $data['reference'])->first();

        return $order === null ? null : [...$this->order($order), 'items' => $order->items->map(fn (OrderItem $item): array => $item->only(['product_name', 'option_name', 'sku', 'quantity', 'unit_price_baisa', 'line_total_baisa', 'currency']))->values()->all()];
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    public function board(array $data, bool $pickup): array
    {
        $states = $pickup ? ['ready_for_pickup'] : ['confirmed', 'accepted', 'preparing', 'ready_for_pickup'];
        $p = Order::query()->with('items')->whereIn('status', $states)->orderBy('created_at')->orderBy('id')
            ->paginate((int) ($data['per_page'] ?? 20), page: (int) ($data['page'] ?? 1));

        return $this->page($p, fn (Order $o): array => [
            'reference' => $o->reference, 'status' => $o->status->getValue(), 'pickup_type' => $o->pickup_type,
            'pickup_at' => $o->pickup_at?->toIso8601String(), 'preparation_open' => $o->canStartScheduledPreparation(),
            'items' => $o->items->map(fn (OrderItem $item): array => $item->only(['product_name', 'option_name', 'sku', 'quantity']))->values()->all(),
        ]);
    }

    /**
     * Paid gross order totals, not a financial ledger.
     *
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    public function sales(array $data): array
    {
        [$from,$to] = $this->dates($data);
        $rows = Order::query()->whereNotNull('paid_at')->whereBetween('paid_at', [$from, $to])
            ->selectRaw('currency, count(*) as order_count, sum(total_baisa) as gross_baisa, sum(discount_baisa) as discount_baisa, sum(vat_baisa) as vat_baisa')
            ->groupBy('currency')->get()->map(fn (Order $o): array => [
                'currency' => $o->currency, 'order_count' => (int) $o->getAttribute('order_count'),
                'gross_baisa' => (int) $o->getAttribute('gross_baisa'), 'discount_baisa' => (int) $o->discount_baisa, 'vat_baisa' => (int) $o->vat_baisa,
            ])->all();

        return ['from' => $data['from'], 'to' => $data['to'], 'timezone' => 'Asia/Muscat', 'basis' => 'paid_at; gross confirmed order amounts before refunds, not ledger revenue', 'totals' => $rows];
    }

    /** @return array<string,mixed> */
    private function order(Order $o): array
    {
        return ['reference' => $o->reference, 'status' => $o->status->getValue(), 'payment_method' => $o->payment_method, 'pickup_type' => $o->pickup_type,
            'pickup_at' => $o->pickup_at?->toIso8601String(), 'paid_at' => $o->paid_at?->toIso8601String(), 'total_baisa' => $o->total_baisa,
            'currency' => $o->currency, 'created_at' => $o->created_at?->toIso8601String()];
    }

    /**
     * @param  array<string,mixed>  $data
     * @return Builder<Order>
     */
    private function orderQuery(array $data): Builder
    {
        $query = Order::query()->when(isset($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->when(isset($data['payment_method']), fn ($q) => $q->where('payment_method', $data['payment_method']));
        if (isset($data['from'],$data['to'])) {
            $query->whereBetween('created_at', $this->dates($data));
        }

        return $query;
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array{Carbon,Carbon}
     */
    private function dates(array $data): array
    {
        $from = Carbon::parse($data['from'], 'Asia/Muscat')->startOfDay();
        $to = Carbon::parse($data['to'], 'Asia/Muscat')->endOfDay();
        abort_if($from->gt($to) || $from->diffInDays($to) >= 93, 422, 'Date range must not exceed 93 days.');

        return [$from->utc(), $to->utc()];
    }

    /**
     * @template T of Model
     *
     * @param  LengthAwarePaginator<int,T>  $p
     * @param  (callable(T): array<string,mixed>)|null  $map
     * @return array<string,mixed>
     */
    private function page(LengthAwarePaginator $p, ?callable $map = null): array
    {
        return ['data' => $map === null ? array_map(fn ($m) => $m->toArray(), $p->items()) : array_map($map, $p->items()),
            'total' => $p->total(), 'current_page' => $p->currentPage(), 'last_page' => $p->lastPage(), 'per_page' => $p->perPage()];
    }
}
