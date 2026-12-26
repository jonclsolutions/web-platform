<?php

/**
 * @file OrderStock.php
 * @path app/Apps/Shop/Services/OrderStock.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Pieces of the orders in the stock: an order sets its pieces aside at once, an order that has not
 *   left yet gives them back by its cancellation or deletion, and goods that were sent come back only when
 *   somebody receives the return - piece by piece, to the stock or written off as damaged. Of an order sent in more
 *   parts (OrderParcels) only the pieces that wait can be given back, the ones in a parcel count as sent.
 * @note Every line remembers how many of its pieces came back (`restocked_quantity`) and how many were written off
 *   (`discarded_quantity`); quantity - both = pieces the order still holds. So nothing is returned twice.
 *   Call the methods inside the transaction of the change, with the order locked.
 * @dependencies Stock (the only place that changes the stock), ShopOrder, ShopOrderItem, ShopStockMovement
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopOrderItem;
use App\Apps\Shop\Models\ShopStockMovement;
use App\Apps\Shop\Support\InsufficientStockException;
use App\Apps\Shop\Support\Refusal;
use App\Apps\Shop\Support\Stock;
use Illuminate\Validation\ValidationException;

final class OrderStock
{
    /**
     * @description Whether the goods of an order are still in the warehouse.
     * @param string $status State of the order.
     * @return bool
     */
    public static function isOnSite(string $status): bool
    {
        return in_array($status, ShopOrder::AWAITING_STATES, true);
    }

    /**
     * @description Whether an order in this state takes no goods (canceled, returned).
     * @param string $status State of the order.
     * @return bool
     */
    public static function isReleased(string $status): bool
    {
        return in_array($status, ShopOrder::STOCK_RELEASED_STATUSES, true);
    }

    /**
     * @description Gives back everything the order still holds and has not sent in a parcel.
     * @param ShopOrder $order The order with its lines.
     * @return void
     */
    public static function release(ShopOrder $order): void
    {
        foreach ($order->items as $item) {
            $held = min($item->heldQuantity(), $item->quantity - $item->sentQuantity());
            self::move($item, $held, ShopStockMovement::RELEASE);
            $item->update(['restocked_quantity' => $item->restocked_quantity + $held]);
        }
    }

    /**
     * @description Sets the pieces that came back aside for the order again; the ones that came back from a parcel stay in the stock.
     * @param ShopOrder $order The order with its lines.
     * @return void
     * @throws InsufficientStockException Somebody else bought them meanwhile.
     */
    public static function hold(ShopOrder $order): void
    {
        foreach ($order->items as $item) {
            $sent = $item->sentQuantity();
            $taken = min((int) $item->restocked_quantity, $item->quantity - $sent);
            self::move($item, -$taken, ShopStockMovement::ORDER);
            $item->update(['restocked_quantity' => $item->restocked_quantity - $taken, 'discarded_quantity' => $sent > 0 ? $item->discarded_quantity : 0]);
        }
    }

    /**
     * @description Moves the pieces after a change of the state. Goods that were sent never come back by the state
     *   itself - they are somewhere on the way and may be damaged (receiveReturn()).
     * @param ShopOrder $order The order with its lines, in the new state.
     * @param string $old State before.
     * @return void
     * @throws InsufficientStockException Not enough pieces to open the order again.
     */
    public static function followStatus(ShopOrder $order, string $old): void
    {
        $new = $order->status;
        if (!self::isOnSite($old) && !self::isReleased($old) && self::isOnSite($new)) {
            // "Sent" was a mistake: nothing has left, so there are no parcels either.
            $order->shipments()->delete();
        }
        $inParts = $order->shipments()->exists();
        if (self::isOnSite($old) && self::isReleased($new)) {
            self::release($order);
        } elseif ((self::isOnSite($new) && !self::isOnSite($old))
            // A canceled order was in fact sent - but pieces received by a partial return stay in the stock.
            || (self::isReleased($old) && !self::isReleased($new) && ($inParts || $order->items->every(fn (ShopOrderItem $item) => $item->heldQuantity() === 0)))) {
            self::hold($order);
        }
        if ($inParts && !self::isOnSite($new) && !self::isReleased($new)) {
            OrderParcels::closeRest($order);
        }
    }

    /**
     * @description Sets aside the pieces of a new line; a line of a canceled / returned order holds nothing.
     * @param ShopOrder $order The order.
     * @param ShopOrderItem $item The stored line.
     * @param string $status State the order had before the edit.
     * @return void
     * @throws InsufficientStockException
     */
    public static function addLine(ShopOrder $order, ShopOrderItem $item, string $status): void
    {
        if (self::isReleased($status)) {
            $item->update(['restocked_quantity' => $item->quantity]);
        } else {
            self::move($item, -$item->quantity, ShopStockMovement::ORDER);
        }
    }

    /**
     * @description Moves the difference of a changed number of pieces, before the line is stored.
     * @param ShopOrderItem $item The line with its old number.
     * @param int $quantity New number of pieces.
     * @param string $status State the order had before the edit.
     * @return void
     * @throws InsufficientStockException
     * @throws ValidationException Fewer pieces than were already sent or returned.
     */
    public static function changeLine(ShopOrderItem $item, int $quantity, string $status): void
    {
        if ($quantity < $item->sentQuantity()) {
            throw Refusal::because('SHOP_LINE_SENT', 'items', 'Fewer pieces than were already sent.');
        }
        if (self::isReleased($status)) {
            // Nothing moves, only what the order would take when it is opened again.
            $item->restocked_quantity = max(0, $quantity - $item->discarded_quantity - $item->heldQuantity());
            return;
        }
        if (!self::isOnSite($status) && $quantity < $item->quantity) {
            self::dropReturned($item, $item->quantity - $quantity);
            return;
        }
        if ($quantity < $item->restocked_quantity + $item->discarded_quantity) {
            throw Refusal::because('SHOP_LINE_RETURNED', 'items', 'Fewer pieces than were already returned.');
        }
        self::move($item, $item->quantity - $quantity, $quantity > $item->quantity ? ShopStockMovement::ORDER : ShopStockMovement::RELEASE);
    }

    /**
     * @description Gives back the pieces of a line that is being removed.
     * @param ShopOrderItem $item The line.
     * @param string $status State the order had before the edit.
     * @return void
     * @throws ValidationException Pieces of the line were already sent.
     */
    public static function removeLine(ShopOrderItem $item, string $status): void
    {
        if ($item->sentQuantity() > 0) {
            throw Refusal::because('SHOP_LINE_SENT', 'items', 'Goods that were already sent cannot be removed.');
        }
        if (!self::isReleased($status) && !self::isOnSite($status)) {
            self::dropReturned($item, $item->quantity);
        } elseif (!self::isReleased($status)) {
            self::move($item, $item->heldQuantity(), ShopStockMovement::RELEASE);
        }
    }

    /**
     * @description Takes pieces that came back off the line of an order that was sent: they are in the stock (or written off) since the return,
     *   so nothing moves again. The others are at the customer, their return has to be received first.
     * @param ShopOrderItem $item The line; its returned pieces change, saved by the caller.
     * @param int $pieces Pieces to take off.
     * @return void
     * @throws \Illuminate\Validation\ValidationException More pieces than came back.
     */
    private static function dropReturned(ShopOrderItem $item, int $pieces): void
    {
        if ($pieces > $item->restocked_quantity + $item->discarded_quantity) {
            throw Refusal::because('SHOP_LINE_AT_CUSTOMER', 'items', 'The customer has the goods. Receive their return first.');
        }
        $restocked = min($pieces, (int) $item->restocked_quantity);
        $item->restocked_quantity -= $restocked;
        $item->discarded_quantity -= $pieces - $restocked;
    }

    /**
     * @description Receives goods that were sent and came back: good pieces go to the stock, the others are written off
     *   (two movements, so the book shows both that they came and that they were damaged).
     * @param ShopOrder $order The order with its lines.
     * @param array<int, array{id: int, restock: int, discard: int}> $lines Pieces by line.
     * @param string|null $note Note of the movements.
     * @return array{restocked: int, discarded: int} Received pieces.
     * @throws ValidationException Order not sent yet, foreign line, more pieces than the customer has, nothing entered.
     */
    public static function receiveReturn(ShopOrder $order, array $lines, ?string $note): array
    {
        $onSite = self::isOnSite($order->status);
        if ($onSite && !$order->shipments()->exists()) {
            throw Refusal::because('SHOP_RETURN_UNSENT', 'items', 'The order has not been sent yet - cancel it instead.');
        }
        $sum = ['restocked' => 0, 'discarded' => 0];
        foreach ($lines as $i => $line) {
            $item = $order->items->firstWhere('id', (int) $line['id']);
            $pieces = (int) $line['restock'] + (int) $line['discard'];
            // Of an order sent only in part the customer has what was in the parcels.
            if (!$item || $pieces > ($onSite ? $item->sentQuantity() - $item->restocked_quantity - $item->discarded_quantity : $item->heldQuantity())) {
                throw Refusal::because('SHOP_RETURN_PIECES', "items.{$i}", 'More pieces than the customer has.');
            }
            self::move($item, $pieces, ShopStockMovement::RETURN, $note);
            self::move($item, -(int) $line['discard'], ShopStockMovement::DAMAGE, $note);
            $item->update([
                'restocked_quantity' => $item->restocked_quantity + (int) $line['restock'],
                'discarded_quantity' => $item->discarded_quantity + (int) $line['discard'],
            ]);
            $sum['restocked'] += (int) $line['restock'];
            $sum['discarded'] += (int) $line['discard'];
        }
        if (array_sum($sum) === 0) {
            throw Refusal::because('SHOP_RETURN_EMPTY', 'items', 'Enter the received pieces.');
        }

        return $sum;
    }

    /**
     * @description A movement of the goods of a line.
     * @param ShopOrderItem $item The line.
     * @param int $pieces Pieces added to the stock (negative = taken out).
     * @param string $reason Reason of the movement.
     * @param string|null $note Note.
     * @return void
     * @throws InsufficientStockException
     */
    private static function move(ShopOrderItem $item, int $pieces, string $reason, ?string $note = null): void
    {
        Stock::change((int) $item->product_id, $item->product_variant_id ? (int) $item->product_variant_id : null, $pieces, $reason, ['order_id' => $item->order_id, 'note' => $note]);
    }
}
