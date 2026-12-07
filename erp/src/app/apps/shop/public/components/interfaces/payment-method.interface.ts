/**
 * @file payment-method.interface.ts
 * @path src/app/apps/shop/public/components/interfaces/payment-method.interface.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A payment method of the public checkout of the e-shop.
 * @dependencies None (plain types).
 */

export interface PaymentMethod {
  id: number;
  name: string;
  code: string;
  provider: string;
  price: number;  
  image_url: string | null;
  description?: string;    
  is_active?: boolean;     
}