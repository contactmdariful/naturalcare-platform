<?php

namespace App\Supa\Rpc;

use App\Supa\Ctx;
use App\Supa\Funcs;
use Illuminate\Support\Facades\DB;

/** Stock adjustments and product archive/delete. */
class Stock extends Base
{
    /** UPDATE products SET stock_quantity = COALESCE(stock_quantity,0) + q */
    public static function bumpProductStock(Ctx $ctx, string $productId, int $q): void
    {
        $cur = DB::table('products')->where('id', $productId)->lockForUpdate()->value('stock_quantity');
        if (DB::table('products')->where('id', $productId)->exists()) {
            self::w($ctx)->updateWhere('products', ['id' => $productId], ['stock_quantity' => ((int) ($cur ?? 0)) + $q]);
        }
    }

    public static function applyStockDelta(Ctx $ctx, ?string $productId, ?int $delta, ?string $reason, ?string $ref): void
    {
        if ($ctx->uid !== null && ! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        $cur = DB::table('products')->where('id', $productId)->lockForUpdate()->first(['stock_quantity']);
        if ($cur && $delta !== null) {
            self::w($ctx)->updateWhere('products', ['id' => $productId], ['stock_quantity' => max(0, ((int) ($cur->stock_quantity ?? 0)) + $delta)]);
        }
    }

    public static function adjustProductStock(Ctx $ctx, ?string $productId, ?string $mode, ?int $value, ?string $reason, ?string $notes): object
    {
        $r = self::bt($reason);
        if ($ctx->uid === null || ! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        if (mb_strlen($r) < 3) {
            self::raise('A reason is required');
        }
        if ($value === null || $value < 0 || $value > 100000) {
            self::raise('Enter a valid quantity (0–100000)');
        }
        if (! in_array($mode, ['add', 'subtract', 'set'], true)) {
            self::raise('Invalid adjustment type');
        }
        $p = DB::table('products')->where('id', $productId)->lockForUpdate()->first(['id', 'stock_quantity']);
        if (! $p) {
            self::raise('Product not found');
        }
        $old = (int) ($p->stock_quantity ?? 0);
        $nw = match ($mode) { 'add' => $old + $value, 'subtract' => $old - $value, default => $value };
        if ($nw < 0) {
            self::raise("Stock cannot go below zero (current $old)");
        }
        if ($nw === $old) {
            return self::obj(['ok' => true, 'unchanged' => true, 'new_stock' => $nw]);
        }
        self::w($ctx)->updateWhere('products', ['id' => $productId], ['stock_quantity' => $nw]);
        self::w($ctx)->insertRow('inventory_adjustments', ['product_id' => $productId, 'variant_id' => null, 'source' => 'manual', 'mode' => $mode,
            'previous_stock' => $old, 'new_stock' => $nw, 'adjustment' => $nw - $old, 'reason' => $r, 'notes' => self::nb($notes),
            'actor_id' => $ctx->uid, 'actor_name' => Funcs::staffDisplayName($ctx->uid)]);

        return self::obj(['ok' => true, 'previous_stock' => $old, 'new_stock' => $nw]);
    }

    public static function adjustVariantStock(Ctx $ctx, ?string $variantId, ?string $mode, ?int $value, ?string $reason, ?string $notes): object
    {
        $r = self::bt($reason);
        if ($ctx->uid === null || ! self::canEditOrders($ctx->uid)) {
            self::raise('not authorized');
        }
        if (mb_strlen($r) < 3) {
            self::raise('A reason is required');
        }
        if ($value === null || $value < 0 || $value > 100000) {
            self::raise('Enter a valid quantity (0–100000)');
        }
        if (! in_array($mode, ['add', 'subtract', 'set'], true)) {
            self::raise('Invalid adjustment type');
        }
        if (in_array($mode, ['add', 'subtract'], true) && $value === 0) {
            self::raise('Quantity must be at least 1');
        }
        $v = DB::table('product_variants as pv')->join('products as p', 'p.id', '=', 'pv.product_id')->where('pv.id', $variantId)
            ->lockForUpdate()->first(['pv.id', 'pv.product_id', 'pv.stock']);
        if (! $v) {
            self::raise('Variant not found');
        }
        $old = (int) ($v->stock ?? 0);
        $nw = match ($mode) { 'add' => $old + $value, 'subtract' => $old - $value, default => $value };
        if ($nw < 0) {
            self::raise("Stock cannot go below zero (current $old)");
        }
        self::w($ctx)->updateWhere('product_variants', ['id' => $variantId], ['stock' => $nw]);
        self::w($ctx)->insertRow('inventory_adjustments', ['product_id' => $v->product_id, 'variant_id' => $variantId, 'source' => 'manual', 'mode' => $mode,
            'previous_stock' => $old, 'new_stock' => $nw, 'adjustment' => $nw - $old, 'reason' => $r, 'notes' => self::nb($notes),
            'actor_id' => $ctx->uid, 'actor_name' => Funcs::staffDisplayName($ctx->uid)]);

        return self::obj(['ok' => true, 'previous_stock' => $old, 'new_stock' => $nw]);
    }

    public static function deleteOrArchiveProduct(Ctx $ctx, ?string $productId, ?string $reason): object
    {
        $r = self::nb($reason);
        if ($ctx->uid === null || ! self::isStaff($ctx->uid)) {
            self::raise('not authorized');
        }
        $p = DB::table('products')->where('id', $productId)->lockForUpdate()->first(['id', 'name', 'stock_quantity', 'is_active']);
        if (! $p) {
            self::raise('Product not found');
        }
        $inOrders = DB::table('order_items')->where('product_id', $productId)->count();
        $inLog = DB::table('inventory_adjustments')->where('product_id', $productId)->count();
        $stock = $p->stock_quantity === null ? null : (int) $p->stock_quantity;
        $log = fn (string $action, array $details) => self::w($ctx)->insertRow('activity_logs', ['user_id' => $ctx->uid, 'action' => $action,
            'entity_type' => 'product', 'entity_id' => $productId, 'details' => self::jenc(self::obj($details))]);
        if ($inOrders > 0 || $inLog > 0 || ($stock ?? 0) > 0
            || DB::table('product_variants')->where('product_id', $productId)->whereRaw('COALESCE(stock,0) > 0')->exists()) {
            self::w($ctx)->updateWhere('products', ['id' => $productId], ['is_active' => 0]);
            $log('archive', ['name' => $p->name, 'reason' => $r, 'order_items' => $inOrders, 'stock_adjustments' => $inLog, 'stock' => $stock]);

            return self::obj(['ok' => true, 'action' => 'archived', 'order_items' => $inOrders, 'stock' => $stock]);
        }
        foreach (['product_images', 'product_categories', 'product_variants'] as $t) {
            self::w($ctx)->deleteWhere($t, ['product_id' => $productId]);
        }
        self::w($ctx)->deleteWhere('products', ['id' => $productId]);
        $log('delete', ['name' => $p->name, 'reason' => $r]);

        return self::obj(['ok' => true, 'action' => 'deleted']);
    }
}
