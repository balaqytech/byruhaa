<?php

namespace App\Support\Mcp;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/** Successful structured-content contracts; tool errors remain MCP isError responses. */
final class StaffMcpOutputSchemas
{
    /** @return array<string, Type> */
    public static function forTool(string $tool, JsonSchema $schema): array
    {
        $event = self::fields($schema, [
            'slug' => 'string', 'name' => 'string', 'starts_at' => '?string', 'ends_at' => '?string',
            'status' => 'string', 'enrollment_status' => 'string', 'requires_contract' => '?boolean',
            'priority' => 'integer', 'event_date' => '?string',
        ]);
        $booking = self::fields($schema, [
            'reference' => 'string', 'state' => 'string', 'contract_status' => 'string', 'participant_count' => 'integer',
        ]) + ['event' => $schema->object($event)->required()];
        $tier = self::fields($schema, [
            'id' => 'integer', 'name' => 'string', 'position' => 'integer', 'seat_capacity' => 'integer',
            'price_baisa' => 'integer', 'currency' => 'string', 'is_active' => 'boolean', 'revision' => 'string',
        ]);
        $discount = self::fields($schema, [
            'id' => 'integer', 'name' => 'string', 'amount_baisa' => 'integer', 'currency' => 'string',
            'starts_at' => '?string', 'ends_at' => '?string', 'minimum_family_members' => '?integer',
            'maximum_family_members' => '?integer', 'is_active' => 'boolean', 'revision' => 'string',
        ]);
        $coupon = self::fields($schema, [
            'id' => 'integer', 'code' => 'string', 'name' => 'string', 'type' => 'string', 'amount_baisa' => '?integer',
            'percentage_basis_points' => '?integer', 'currency' => 'string', 'expires_at' => 'string',
            'minimum_family_members' => 'integer', 'maximum_family_members' => '?integer',
            'maximum_uses' => '?integer', 'maximum_uses_per_customer' => '?integer', 'is_active' => 'boolean', 'revision' => 'string',
        ]);
        $plan = self::fields($schema, ['id' => 'integer', 'name' => 'string', 'is_active' => 'boolean', 'revision' => 'string'])
            + ['installments' => self::rows($schema, self::fields($schema, [
                'id' => 'integer', 'event_payment_plan_id' => 'integer', 'name' => '?string',
                'sequence' => 'integer', 'percentage' => 'integer', 'due_date' => 'string',
            ]))];
        $category = self::fields($schema, ['id' => 'integer', 'slug' => 'string', 'name' => 'string', 'short_name' => '?string',
            'description' => '?string', 'is_active' => 'boolean', 'sort_order' => 'integer', 'revision' => 'string']);
        $product = self::fields($schema, [
            'id' => 'integer', 'slug' => 'string', 'name' => 'string', 'category_id' => 'integer',
            'status' => 'string', 'is_featured' => 'boolean', 'sort_order' => 'integer', 'revision' => 'string',
        ]);
        $option = self::fields($schema, [
            'id' => 'integer', 'product_id' => 'integer', 'name' => 'string', 'sku' => 'string',
            'price_baisa' => 'integer', 'member_price_baisa' => '?integer', 'currency' => 'string',
            'is_default' => 'boolean', 'is_available' => 'boolean', 'tracks_inventory' => 'boolean', 'stock_on_hand' => 'integer',
            'reserved_quantity' => 'integer', 'available_quantity' => '?integer', 'revision' => 'string',
        ]);
        $order = self::fields($schema, [
            'reference' => 'string', 'status' => 'string', 'payment_method' => '?string', 'pickup_type' => '?string',
            'pickup_at' => '?string', 'paid_at' => '?string', 'total_baisa' => 'integer', 'currency' => 'string', 'created_at' => '?string',
        ]);
        $item = self::fields($schema, ['product_name' => 'string', 'option_name' => 'string', 'sku' => 'string', 'quantity' => 'integer']);
        $page = self::fields($schema, ['total' => 'integer', 'current_page' => 'integer', 'last_page' => 'integer', 'per_page' => 'integer']);

        return match ($tool) {
            'get_event' => $event,
            'list_events' => self::fields($schema, ['total' => 'integer', 'page' => 'integer', 'per_page' => 'integer']) + ['items' => self::rows($schema, $event)],
            'get_booking' => $booking,
            'list_bookings' => self::fields($schema, ['total' => 'integer', 'page' => 'integer', 'per_page' => 'integer']) + ['items' => self::rows($schema, $booking)],
            'get_event_details' => $event + self::fields($schema, [
                'type' => 'string', 'booking_approval_mode' => '?string', 'subtitle' => '?string', 'excerpt' => '?string',
                'location' => '?string', 'schedule_text' => '?string', 'minimum_age' => 'integer', 'maximum_age' => 'integer',
                'interest_requires_student' => 'boolean', 'interest_minimum_grade' => '?integer', 'interest_maximum_grade' => '?integer',
                'seat_capacity' => 'integer', 'price_baisa' => 'integer', 'currency' => 'string',
                'remaining_seats' => 'integer', 'held_seats' => 'integer', 'reserved_seats' => 'integer', 'revision' => 'string',
            ]) + ['price_tiers' => self::rows($schema, $tier)],
            'get_booking_details' => self::fields($schema, [
                'reference' => 'string', 'state' => 'string', 'contract_status' => 'string', 'customer_name' => 'string',
                'event_title' => 'string', 'event_slug' => 'string', 'amount_baisa' => 'integer', 'paid_baisa' => 'integer',
                'currency' => 'string', 'payment_status' => 'string', 'refund_review_required' => 'boolean',
            ]) + ['participants' => self::rows($schema, self::fields($schema, [
                'name' => 'string', 'grade' => '?string', 'contract_state' => '?string', 'signed_at' => '?string',
            ]))],
            'list_event_discounts' => $page + ['data' => self::rows($schema, $discount)],
            'list_event_coupons' => $page + ['data' => self::rows($schema, $coupon)],
            'list_event_payment_plans' => $page + ['data' => self::rows($schema, $plan)],
            'approve_booking', 'reject_booking', 'change_store_order_status', 'change_barista_order_status', 'complete_pickup_order' => self::fields($schema, ['reference' => 'string', 'status' => 'string']),
            'cancel_booking' => self::fields($schema, ['reference' => 'string', 'status' => 'string', 'refund_review_required' => 'boolean', 'paid_baisa' => 'integer', 'currency' => 'string']),
            'create_event', 'update_store_product', 'publish_store_product' => self::fields($schema, ['slug' => 'string', 'status' => 'string']),
            'update_event' => self::fields($schema, ['slug' => 'string', 'status' => 'string']) + ['updated' => $schema->array()->items($schema->string())->required()],
            'create_event_discount', 'update_event_discount' => self::fields($schema, ['slug' => 'string', 'discount_id' => 'integer', 'is_active' => 'boolean', 'amount_baisa' => 'integer']),
            'create_event_price_tier', 'update_event_price_tier' => self::fields($schema, ['slug' => 'string', 'tier_id' => 'integer', 'price_baisa' => 'integer']),
            'create_event_coupon', 'update_event_coupon' => self::fields($schema, ['slug' => 'string', 'coupon_id' => 'integer', 'code' => 'string', 'is_active' => 'boolean']),
            'create_event_payment_plan', 'update_event_payment_plan' => self::fields($schema, ['slug' => 'string', 'plan_id' => 'integer', 'is_active' => 'boolean']),
            'list_store_categories' => $page + ['data' => self::rows($schema, $category)],
            'list_store_products' => $page + ['data' => self::rows($schema, $product)],
            'get_store_product' => $product + self::fields($schema, ['description' => '?string', 'source_name' => '?string', 'author_name' => '?string', 'display_tag' => '?string', 'featured_sort_order' => 'integer']) + [
                'allergens' => $schema->array()->items($schema->string())->nullable()->required(),
                'options' => self::rows($schema, $option),
            ],
            'list_store_orders' => $page + ['data' => self::rows($schema, $order)],
            'get_store_order' => $order + ['items' => self::rows($schema, $item + self::fields($schema, ['unit_price_baisa' => 'integer', 'line_total_baisa' => 'integer', 'currency' => 'string']))],
            'list_barista_orders', 'list_pickup_orders' => $page + ['data' => self::rows($schema, self::fields($schema, [
                'reference' => 'string', 'status' => 'string', 'pickup_type' => '?string', 'pickup_at' => '?string', 'preparation_open' => 'boolean',
            ]) + ['items' => self::rows($schema, $item)])],
            'get_store_sales_summary' => self::fields($schema, ['from' => 'string', 'to' => 'string', 'timezone' => 'string', 'basis' => 'string'])
                + ['totals' => self::rows($schema, self::fields($schema, ['currency' => 'string', 'order_count' => 'integer', 'gross_baisa' => 'integer', 'discount_baisa' => 'integer', 'vat_baisa' => 'integer']))],
            'create_store_category', 'update_store_category' => self::fields($schema, ['id' => 'integer', 'slug' => 'string', 'name' => 'string', 'is_active' => 'boolean']),
            'create_store_product' => self::fields($schema, ['slug' => 'string', 'status' => 'string', 'option_id' => 'integer']),
            'create_store_product_option', 'update_store_product_option' => self::fields($schema, ['id' => 'integer', 'sku' => 'string', 'price_baisa' => 'integer', 'member_price_baisa' => '?integer', 'is_default' => 'boolean', 'is_available' => 'boolean']),
            'set_store_default_option' => self::fields($schema, ['id' => 'integer', 'sku' => 'string', 'is_default' => 'boolean']),
            'adjust_store_stock' => self::fields($schema, ['id' => 'integer', 'product_option_id' => 'integer', 'quantity_change' => 'integer', 'stock_before' => 'integer', 'stock_after' => 'integer']),
            default => throw new \LogicException('Missing staff MCP output contract.'),
        };
    }

    /**
     * @param  array<string, string>  $types
     * @return array<string, Type>
     */
    private static function fields(JsonSchema $schema, array $types): array
    {
        $fields = [];
        foreach ($types as $name => $type) {
            $field = match (ltrim($type, '?')) {
                'integer' => $schema->integer(),
                'boolean' => $schema->boolean(),
                default => $schema->string(),
            };
            $fields[$name] = $field->required()->nullable(str_starts_with($type, '?'));
        }

        return $fields;
    }

    /** @param array<string, Type> $fields */
    private static function rows(JsonSchema $schema, array $fields): Type
    {
        return $schema->array()->items($schema->object($fields))->required();
    }
}
