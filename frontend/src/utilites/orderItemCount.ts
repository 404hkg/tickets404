import type {OrderItem} from "../types.ts";

export const getOrderItemCount = (item: Pick<OrderItem, 'quantity' | 'active_item_count'>): number =>
    item.active_item_count ?? item.quantity;
