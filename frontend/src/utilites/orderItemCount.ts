import type {OrderItem} from "../types.ts";

export const getOrderItemCount = (item: Pick<OrderItem, 'quantity'> & Partial<Pick<OrderItem, 'active_item_count' | 'product_type'>>): number =>
    item.product_type && item.product_type !== 'TICKET'
        ? item.quantity
        : item.active_item_count ?? item.quantity;
