<?php

namespace App\Modules\Store\Mcp;

use App\Modules\Identity\Models\User;
use App\Modules\Store\Actions\AdjustStock;
use App\Modules\Store\Actions\ChangeOrderState;
use App\Modules\Store\Actions\PublishProduct;
use App\Modules\Store\Actions\SetDefaultProductOption;
use App\Modules\Store\Enums\ProductStatus;
use App\Modules\Store\Models\Category;
use App\Modules\Store\Models\Order;
use App\Modules\Store\Models\Product;
use App\Modules\Store\States\Order\Accepted;
use App\Modules\Store\States\Order\Cancelled;
use App\Modules\Store\States\Order\Completed;
use App\Modules\Store\States\Order\Preparing;
use App\Modules\Store\States\Order\ReadyForPickup;
use App\Modules\Store\States\Order\Rejected;
use App\Support\Mcp\StaffMcpRevision;
use Illuminate\Support\Arr;

final class StoreMcpManagement
{
    /** @param list<string> $permissions */
    public function allowed(User $user, array $permissions): bool
    {
        if (! config('staff-mcp.enabled')) {
            return false;
        }
        foreach ($permissions as $permission) {
            if (str_contains($permission, 'Board') || str_contains($permission, 'BaristaOrders') || str_contains($permission, 'PickupOrders')) {
                if (! $user->can($permission)) {
                    return false;
                }
            } elseif (! $user->isPanelAdministrator() && ! $user->can($permission)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    public function execute(User $user, string $operation, array $data, ?string $expectedRevision = null): array
    {
        if ($expectedRevision !== null) {
            $record = match ($operation) {
                'update_store_category' => Category::query()->whereKey($data['category_id'])->lockForUpdate()->firstOrFail(),
                'update_store_product', 'publish_store_product' => $this->product($data),
                'update_store_product_option', 'set_store_default_option' => $this->product($data)->options()->whereKey($data['option_id'])->lockForUpdate()->firstOrFail(),
                default => abort(422, 'This tool does not support an expected revision.'),
            };
            abort_unless(hash_equals(StaffMcpRevision::of($record->getRawOriginal()), $expectedRevision), 409, 'Record changed; read the current record first.');
        }

        return match ($operation) {
            'create_store_category' => $this->createCategory($data),
            'update_store_category' => $this->updateCategory($data),
            'create_store_product' => $this->createProduct($data),
            'update_store_product' => $this->updateProduct($data),
            'publish_store_product' => $this->publishProduct($data),
            'create_store_product_option' => $this->createOption($data),
            'update_store_product_option' => $this->updateOption($data),
            'set_store_default_option' => $this->setDefault($data),
            'adjust_store_stock' => $this->adjustStock($user, $data),
            'change_store_order_status','change_barista_order_status','complete_pickup_order' => $this->changeOrder($user, $operation, $data),
            default => abort(404),
        };
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function createCategory(array $data): array
    {
        return Category::query()->create($data)->only(['id', 'slug', 'name', 'is_active']);
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function updateCategory(array $data): array
    {
        $category = Category::query()->whereKey($data['category_id'])->lockForUpdate()->firstOrFail();
        $changes = Arr::except($data, ['category_id']);
        abort_if($changes === [], 422, 'At least one change is required.');
        $category->update($changes);

        return $category->only(['id', 'slug', 'name', 'is_active']);
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function createProduct(array $data): array
    {
        $category = Category::query()->whereKey($data['category_id'])->lockForUpdate()->firstOrFail();
        $product = Product::query()->create([...Arr::only($data, ['slug', 'name', 'description', 'category_id', 'source_name', 'author_name', 'display_tag', 'sort_order', 'is_featured', 'featured_sort_order']), 'category_id' => $category->id, 'status' => ProductStatus::Draft]);
        $option = $product->options()->create([
            'name' => $data['option_name'], 'sku' => $data['sku'], 'price_baisa' => $data['price_baisa'],
            'member_price_baisa' => $data['member_price_baisa'] ?? null, 'tracks_inventory' => $data['tracks_inventory'] ?? false,
            'currency' => 'OMR', 'stock_on_hand' => 0, 'is_default' => true,
        ]);

        return ['slug' => $product->slug, 'status' => $product->status->value, 'option_id' => $option->id];
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function updateProduct(array $data): array
    {
        if (isset($data['category_id'])) {
            Category::query()->whereKey($data['category_id'])->lockForUpdate()->firstOrFail();
        }
        $product = $this->product($data);
        $changes = Arr::except($data, ['slug']);
        abort_if($changes === [], 422, 'At least one change is required.');
        $product->update($changes);
        if ($product->status === ProductStatus::Active) {
            app(PublishProduct::class)->execute($product);
        }

        return ['slug' => $product->slug, 'status' => $product->status->value];
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function publishProduct(array $data): array
    {
        $product = app(PublishProduct::class)->execute($this->product($data));

        return ['slug' => $product->slug, 'status' => $product->status->value];
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function createOption(array $data): array
    {
        $product = $this->product($data);
        $option = $product->options()->create([...Arr::except($data, ['slug']), 'currency' => 'OMR', 'stock_on_hand' => 0, 'is_default' => false]);

        return $option->only(['id', 'sku', 'price_baisa', 'member_price_baisa', 'is_default', 'is_available']);
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function updateOption(array $data): array
    {
        $product = $this->product($data);
        $option = $product->options()->whereKey($data['option_id'])->lockForUpdate()->firstOrFail();
        $changes = Arr::except($data, ['slug', 'option_id']);
        abort_if($changes === [], 422, 'At least one change is required.');
        $option->update($changes);
        if ($product->status === ProductStatus::Active) {
            app(PublishProduct::class)->execute($product);
        }

        return $option->only(['id', 'sku', 'price_baisa', 'member_price_baisa', 'is_default', 'is_available']);
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function setDefault(array $data): array
    {
        $product = $this->product($data);
        $option = $product->options()->whereKey($data['option_id'])->lockForUpdate()->firstOrFail();
        $option = app(SetDefaultProductOption::class)->execute($option);
        if ($product->status === ProductStatus::Active) {
            app(PublishProduct::class)->execute($product);
        }

        return $option->only(['id', 'sku', 'is_default']);
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function adjustStock(User $user, array $data): array
    {
        $option = $this->product($data)->options()->whereKey($data['option_id'])->lockForUpdate()->firstOrFail();
        abort_unless($option->stock_on_hand === (int) $data['expected_stock_on_hand'], 409, 'Stock changed; read the current product first.');
        $movement = app(AdjustStock::class)->execute($option, (int) $data['quantity_change'], (string) $data['reason'], $user->id);

        return $movement->only(['id', 'product_option_id', 'quantity_change', 'stock_before', 'stock_after']);
    }

    /** @param array<string,mixed> $data */
    private function product(array $data): Product
    {
        return Product::query()->where('slug', $data['slug'])->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function changeOrder(User $user, string $operation, array $data): array
    {
        $order = Order::query()->where('reference', $data['reference'])->lockForUpdate()->firstOrFail();
        $current = $order->status->getValue();
        abort_unless($current === $data['expected_status'], 409, 'Order state changed; read the current order first.');
        $target = $operation === 'complete_pickup_order' ? 'completed' : $data['status'];
        $scheduled = $order->pickup_type === 'scheduled';
        if ($operation === 'change_barista_order_status') {
            abort_unless(match ($target) {
                'accepted' => $current === 'confirmed' && $scheduled,
                'preparing' => in_array($current, ['confirmed', 'accepted'], true) && ! ($current === 'confirmed' && $scheduled) && $order->canStartScheduledPreparation(),
                'ready_for_pickup' => $current === 'preparing',
                default => false,
            }, 422, 'This barista transition is not available.');
        } elseif ($operation === 'complete_pickup_order') {
            abort_unless($current === 'ready_for_pickup', 422, 'Only ready orders can be handed over.');
        } else {
            abort_if($scheduled && $target === 'preparing', 422, 'Use the barista workflow for scheduled preparation.');
            abort_if(in_array($target, ['cancelled', 'rejected'], true) && blank(trim((string) ($data['note'] ?? ''))), 422, 'A cancellation/rejection reason is required.');
        }
        $class = match ($target) {
            'accepted' => Accepted::class, 'preparing' => Preparing::class, 'ready_for_pickup' => ReadyForPickup::class,
            'completed' => Completed::class, 'cancelled' => Cancelled::class, 'rejected' => Rejected::class,
            default => abort(422, 'Unsupported order state.'),
        };
        $updated = app(ChangeOrderState::class)->execute($order, $class, $user->id, $data['note'] ?? null);

        return ['reference' => $updated->reference, 'status' => $updated->status->getValue()];
    }
}
