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
import { ApiEnvelope, ApiPage } from '../../../../../shared/interfaces/api-envelope';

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

  /** @description Query with the currency chosen by the visitor (none = the default one of the shop). */
  private inCurrency(params = new HttpParams()): HttpParams {
    const chosen = this.currency.chosen();
    return chosen ? params.set('currency', chosen) : params;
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

    return this.http.get<ApiPage<any>>(`${this.apiUrl}/products`, { params: this.inCurrency(httpParams) })
      .pipe(catchError(this.handleError));
  }

  /**
   * @description Retrieves the full list of categories for filter navigation.
   */
  getCategories(): Observable<any> {
    return this.http.get<ApiEnvelope<any[]>>(`${this.apiUrl}/categories`, {
      params: new HttpParams().set('no_pagination', 'true')
    }).pipe(map(r => r.data), catchError(this.handleError));
  }

  /**
   * @description Fetches active shipping methods for the current shop configuration.
   */
  getShippingMethods(): Observable<any> {
    return this.http.get<ApiEnvelope<any[]>>(`${this.apiUrl}/shipping-methods`, {
      params: new HttpParams().set('no_pagination', 'true')
    }).pipe(map(r => r.data), catchError(this.handleError));
  }

  /**
   * @description Fetches active payment methods for the checkout flow.
   */
  getPaymentMethods(): Observable<any> {
    return this.http.get<ApiEnvelope<any[]>>(`${this.apiUrl}/payment-methods`, {
      params: new HttpParams().set('no_pagination', 'true')
    }).pipe(map(r => r.data), catchError(this.handleError));
  }

  /**
   * @description Fetches detailed information for a specific product.
   * @param slugOrId Identifier used to look up the product.
   */
  getProductDetail(slugOrId: string | number): Observable<any> {
    return this.http.get<ApiEnvelope<any>>(`${this.apiUrl}/products/${slugOrId}`, { params: this.inCurrency() })
      .pipe(map(r => r.data), catchError(this.handleError));
  }

  /**
   * @description Price of the cart with the chosen shipping, payment and coupon - calculated by the same code
   *   as the order. Nothing is stored.
   * @param request What to price.
   */
  getQuote(request: QuoteRequest): Observable<CartQuote> {
    return this.http.post<ApiEnvelope<CartQuote>>(`${environment.base_api_url}/shop/checkout/quote`, request).pipe(map(r => r.data));
  }

  /**
   * @description Submits order data to the checkout workflow.
   * @param payload User and order details.
   */
  createOrder(payload: any): Observable<any> {
    return this.http.post<ApiEnvelope<any>>(`${environment.base_api_url}/shop/checkout/create-order`, payload).pipe(map(r => r.data));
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
   * @note Translates specific status codes (404, 422, 500) into actionable error messages.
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
    return throwError(() => new Error(errorMessage));
  };
}
