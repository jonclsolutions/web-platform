/**
 * @file public-data.service.ts
 * @path src/app/apps/shop/public/components/services/public-data.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Provides a centralized service for fetching public-facing e-shop data from the API, including product catalogs, cart validation, and checkout operations.
 * @dependencies
 * - HttpClient: Facilitates HTTP communication with the backend.
 * - RxJS: Handles asynchronous data streams and error handling.
 * - environment: Provides base API URL configuration.
 */

import { Injectable, inject } from '@angular/core';
import { HttpClient, HttpErrorResponse, HttpParams } from '@angular/common/http';
import { Observable, throwError } from 'rxjs';
import { catchError, map } from 'rxjs/operators';
import { environment } from '../../../../../../environments/environment';
import { LocalizationService } from '../../../../../shared/services/localization.service';
import { CurrencyService } from './currency.service';
import { CartQuote, QuoteRequest } from '../interfaces/cart-quote.interface';
import { OrderReview, PublicOrder } from '../interfaces/public-order.interface';
import { ApiEnvelope, ApiPage } from '../../../../../shared/interfaces/api-envelope';

/** An attribute the goods of the catalogue can be filtered by. */
export interface CatalogAttribute { id: number; name: string; values: { id: number; name: string }[]; }

/**
 * @description Service for handling all public e-shop API interactions.
 * @usage Consumed by storefront components to display products, handle cart validation, and process orders.
 * @note Implements standard error handling to translate HTTP error codes into user-friendly messages.
 */
@Injectable({
  providedIn: 'root'
})
export class ShopPublicService {
  /** Base endpoint for public e-shop routes (Laravel: shop/public) */
  private readonly apiUrl = `${environment.base_api_url}/shop/public`;

  private readonly currency = inject(CurrencyService);

  constructor(private http: HttpClient, private localizationService: LocalizationService) { }

  /** @description Query with the language of the page and the currency chosen by the visitor (none = the default one of the shop). */
  private forVisitor(params = new HttpParams()): HttpParams {
    const chosen = this.currency.chosen();
    const query = params.set('lang', this.localizationService.getCurrentLanguage());
    return chosen ? query.set('currency', chosen) : query;
  }

  /**
   * @description Fetches a paginated/filtered list of products.
   * @param params Key-value pairs representing filter criteria.
   * @returns Observable of the page `{data, meta: {total, per_page, current_page, last_page}}`.
   */
  getProducts(params: any = {}): Observable<ApiPage<any>> {
    let httpParams = new HttpParams();
    Object.keys(params).forEach(key => {
      const value = params[key];
      if (value !== null && value !== undefined && value !== '') {
        httpParams = httpParams.set(key, value.toString());
      }
    });

    return this.http.get<ApiPage<any>>(`${this.apiUrl}/products`, { params: this.forVisitor(httpParams) })
      .pipe(catchError(this.handleError));
  }

  /**
   * @description Retrieves the full list of categories for filter navigation.
   */
  getCategories(): Observable<any> {
    return this.http.get<ApiEnvelope<any[]>>(`${this.apiUrl}/categories`, {
      params: this.forVisitor(new HttpParams().set('no_pagination', 'true'))
    }).pipe(map(r => r.data), catchError(this.handleError));
  }

  /**
   * @description Attributes with values the goods of a category / a search can be filtered by.
   * @param choices Address of the category, searched text, chosen values ("3,7").
   */
  getAttributes(choices: { category: string; search: string; values: string }): Observable<CatalogAttribute[]> {
    const params = Object.entries(choices).reduce((all, [key, value]) => (value ? all.set(key, value) : all), new HttpParams());
    return this.http.get<ApiEnvelope<CatalogAttribute[]>>(`${this.apiUrl}/attributes`, { params: this.forVisitor(params) }).pipe(map(r => r.data), catchError(this.handleError));
  }

  /**
   * @description Fetches active shipping methods for the current shop configuration.
   */
  getShippingMethods(): Observable<any> {
    return this.http.get<ApiEnvelope<any[]>>(`${this.apiUrl}/shipping-methods`, {
      params: this.forVisitor(new HttpParams().set('no_pagination', 'true'))
    }).pipe(map(r => r.data), catchError(this.handleError));
  }

  /**
   * @description Fetches active payment methods for the checkout flow.
   */
  getPaymentMethods(): Observable<any> {
    return this.http.get<ApiEnvelope<any[]>>(`${this.apiUrl}/payment-methods`, {
      params: this.forVisitor(new HttpParams().set('no_pagination', 'true'))
    }).pipe(map(r => r.data), catchError(this.handleError));
  }

  /**
   * @description Fetches detailed information for a specific product, with the stores it can be picked up in (`pickup_stores`), its parameters, files
   *   (`downloads`) and related goods; [] = none, or the e-shop does not use them. `reviews` = their average, null = none.
   * @param slugOrId Identifier used to look up the product.
   */
  getProductDetail(slugOrId: string | number): Observable<any> {
    return this.http.get<ApiEnvelope<any> & { meta?: { pickup_stores?: unknown[]; parameters?: unknown[]; downloads?: unknown[]; related?: unknown[]; reviews?: { average: number; count: number } } }>(`${this.apiUrl}/products/${slugOrId}`, { params: this.forVisitor() })
      .pipe(map(r => ({ ...r.data, pickup_stores: r.meta?.pickup_stores ?? [], parameters: r.meta?.parameters ?? [], downloads: r.meta?.downloads ?? [], related: r.meta?.related ?? [], reviews: r.meta?.reviews ?? null })), catchError(this.handleError));
  }

  /**
   * @description Reviews of a product, newest first.
   * @param product Product id.
   * @param page Page from 1.
   */
  getReviews(product: number, page: number): Observable<{ reviews: { id: number; rating: number; author: string | null; content: string | null; created_at: string }[]; more: boolean }> {
    return this.http.get<any>(`${this.apiUrl}/products/${product}/reviews`, { params: { page } }).pipe(map(r => ({ reviews: r.data ?? [], more: (r.meta?.current_page ?? 1) < (r.meta?.last_page ?? 1) })));
  }

  /**
   * @description Asks for one reminder of the unfinished purchase.
   * @param email Address.
   * @param items The cart.
   * @param replaces Secret of the last answer - its address is forgotten.
   * @returns Secret to take the wish back and whether the owner of the mailbox has confirmed the wish.
   */
  askReminder(email: string, items: { product_id: number; product_variant_id: number | null; quantity: number }[], replaces: string | null): Observable<{ token: string; confirmed: boolean }> {
    const cart = items.map(item => ({ product_id: Number(item.product_id), product_variant_id: item.product_variant_id ? Number(item.product_variant_id) : null, quantity: Number(item.quantity) }));
    return this.http.post<ApiEnvelope<{ token: string; confirmed: boolean }>>(`${this.apiUrl}/cart-reminders`, { email, consent: true, items: cart, replaces, lang: this.localizationService.getCurrentLanguage() }).pipe(map(r => r.data));
  }

  /** @description Confirms a reminder by the link of the e-mail, false = the link does not work any more. */
  confirmReminder(token: string): Observable<boolean> {
    return this.http.post<ApiEnvelope<{ confirmed: boolean }>>(`${this.apiUrl}/cart-reminders/confirm`, { token }).pipe(map(r => r.data.confirmed));
  }

  /** @description Deletes the address of a reminder. */
  forgetReminder(token: string): Observable<unknown> {
    return this.http.post(`${this.apiUrl}/cart-reminders/forget`, { token });
  }

  /** @description The cart of the link of a reminder, [] = the link does not work any more. */
  getReminderCart(token: string): Observable<{ product_id: number; product_variant_id: number | null; quantity: number }[]> {
    return this.http.post<ApiEnvelope<{ product_id: number; product_variant_id: number | null; quantity: number }[]>>(`${this.apiUrl}/cart-reminders/cart`, { token }).pipe(map(r => r.data ?? []));
  }

  /**
   * @description Publishes, changes or takes back (`rating` null) the review of goods of an order.
   * @param number Order number.
   * @param key Secret of the link.
   * @param review The review.
   */
  sendReview(number: string, key: string, review: OrderReview): Observable<PublicOrder> {
    const { product_id, rating, author, content } = review;
    return this.http.post<ApiEnvelope<PublicOrder>>(`${this.apiUrl}/orders/${encodeURIComponent(number)}/review`, { key, product_id, rating, author: author?.trim() || null, content: content?.trim() || null }).pipe(map(r => r.data));
  }

  /** @description Address of a file of a product; the browser downloads it with its name in the language of the page. */
  productFileUrl(product: number, file: number): string {
    return `${this.apiUrl}/products/${product}/files/${file}?lang=${encodeURIComponent(this.localizationService.getCurrentLanguage())}`;
  }

  /**
   * @description Price of the cart with the chosen shipping, payment and coupon - calculated by the same code
   *   as the order. Nothing is stored.
   * @param request What to price.
   */
  getQuote(request: QuoteRequest): Observable<CartQuote> {
    return this.http.post<ApiEnvelope<CartQuote>>(`${environment.base_api_url}/shop/checkout/quote`, { ...request, lang: this.localizationService.getCurrentLanguage() }).pipe(map(r => r.data));
  }

  /**
   * @description Submits order data to the checkout workflow.
   * @param payload User and order details.
   * @returns The order with `order_key`, the secret of its page, and `pay_online` = the buyer goes on to the payment page.
   */
  createOrder(payload: any): Observable<any> {
    return this.http.post<ApiEnvelope<any> & { meta?: { order_key?: string; pay_online?: boolean } }>(`${environment.base_api_url}/shop/checkout/create-order`, payload)
      .pipe(map(r => ({ ...r.data, order_key: r.meta?.order_key, pay_online: !!r.meta?.pay_online })));
  }

  /**
   * @description An order for its buyer. The original error reaches the page (404 = wrong or expired link).
   * @param number Order number.
   * @param secret {key} of the link, or {payment} = the token of the way back from the payment page - in the body, so that
   *   it stays out of the logs of servers.
   */
  getOrder(number: string, secret: { key: string } | { payment: string }): Observable<PublicOrder> {
    return this.http.post<ApiEnvelope<PublicOrder> & { meta?: { order_key?: string } }>(`${this.apiUrl}/orders/${encodeURIComponent(number)}`, secret)
      .pipe(map(r => ({ ...r.data, order_key: r.meta?.order_key })));
  }

  /**
   * @description Address of the payment page of an order. The original error reaches the page (409 = nothing to pay any more).
   * @param number Order number.
   * @param key Secret of the link.
   */
  payOrder(number: string, key: string): Observable<string> {
    return this.http.post<ApiEnvelope<{ url: string }>>(`${this.apiUrl}/orders/${encodeURIComponent(number)}/pay`, { key }).pipe(map(r => r.data.url));
  }

  /**
   * @description The buyer cancels the order, or chooses another payment. The original error reaches the page (409 = it is not possible any more).
   * @param number Order number.
   * @param key Secret of the link.
   * @param paymentMethodId Chosen payment, null = cancel the order.
   */
  changeOrder(number: string, key: string, paymentMethodId: number | null): Observable<PublicOrder> {
    const [what, body] = paymentMethodId === null ? ['cancel', { key }] : ['payment-method', { key, payment_method_id: paymentMethodId }];
    return this.http.post<ApiEnvelope<PublicOrder>>(`${this.apiUrl}/orders/${encodeURIComponent(number)}/${what}`, body).pipe(map(r => r.data));
  }

  /**
   * @description The PDF of a document of an order.
   * @param number Order number.
   * @param key Secret of the link.
   * @param invoice Document id.
   */
  getInvoice(number: string, key: string, invoice: number): Observable<Blob> {
    return this.http.post(`${this.apiUrl}/orders/${encodeURIComponent(number)}/invoices/${invoice}`, { key }, { responseType: 'blob' });
  }

  /**
   * @description Sends a withdrawal from the contract. The original error reaches the page - it explains
   *   the refusals itself.
   * @param payload {name, order_number, email, scope, lang} + captcha fields.
   * @returns {submitted_at, order_number}.
   */
  sendWithdrawal(payload: Record<string, unknown>): Observable<{ submitted_at: string; order_number: string }> {
    return this.http.post<ApiEnvelope<{ submitted_at: string; order_number: string }>>(`${this.apiUrl}/withdrawals`, payload).pipe(map(r => r.data));
  }

  /**
   * @description Centralized error handler for HTTP requests.
   * @param error Standard HttpErrorResponse object.
   * @note Translates specific status codes (404, 422, 500) into actionable error messages; `status` stays on the error.
   */
  private handleError = (error: HttpErrorResponse) => {
    const text = (key: string) => this.localizationService.getText(`api_errors.${key}`);
    let errorMessage = text('generic');
    if (error.error instanceof ErrorEvent) {
      errorMessage = text('network').replace('{message}', error.error.message);
    } else {
      console.error(`Status: ${error.status}, Body:`, error.error);
      switch (error.status) {
        case 404: errorMessage = text('not_found'); break;
        // Translated only - the API message is English (finding #53).
        case 422: errorMessage = text('quantity_unavailable'); break;
        case 429: errorMessage = text('too_many_requests'); break;
        case 500: errorMessage = text('server'); break;
      }
    }
    return throwError(() => Object.assign(new Error(errorMessage), { status: error.status }));
  };
}
