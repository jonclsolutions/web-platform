/**
 * @file loading.interceptor.ts
 * @path src/app/core/interceptors/loading.interceptor.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Interceptor that tracks global HTTP activity to manage the application's loading state.
 *   A background request (BACKGROUND_REQUEST - parts of a dashboard, polling) is not counted: it
 *   must never cover the whole page with the overlay.
 * @dependencies
 * - LoadingService: Used to toggle the global loading visibility.
 * - BACKGROUND_REQUEST: context token of a background request.
 */

import { Injectable } from '@angular/core';
import { HttpInterceptor, HttpRequest, HttpHandler, HttpEvent } from '@angular/common/http';
import { Observable } from 'rxjs';
import { finalize } from 'rxjs/operators';
import { LoadingService } from '../services/loading.service';
import { BACKGROUND_REQUEST } from './background-request';

/**
 * @description Monitors all outgoing HTTP requests and controls a loading indicator.
 * @usage Registered in the application configuration to automatically handle UI loading states.
 * @note Implements a 500ms delay before showing the indicator to prevent flickering on fast requests.
 */
@Injectable()
export class LoadingInterceptor implements HttpInterceptor {
  private activeRequests = 0;

  constructor(private loadingService: LoadingService) { }

  /**
   * @description Intercepts HTTP requests, tracks active counts, and manages the loading indicator.
   * @param request The outgoing HTTP request.
   * @param next The next handler in the interceptor chain.
   * @returns {Observable<HttpEvent<any>>} The request stream.
   * @note If multiple requests are fired, the loading state persists until all are finalized.
   */
  intercept(request: HttpRequest<any>, next: HttpHandler): Observable<HttpEvent<any>> {
    // a part of the page loading in the background shows its own state, not the overlay
    if (request.context.get(BACKGROUND_REQUEST)) return next.handle(request);
    this.activeRequests++;

    /**
     * @description Delayed trigger to show the loading indicator.
     * @note Only triggers if the request takes longer than 500ms, enhancing user experience by avoiding micro-flickers.
     */
    const timer = setTimeout(() => {
      if (this.activeRequests > 0) {
        this.loadingService.show();
      }
    }, 500);

    return next.handle(request).pipe(
      finalize(() => {
        clearTimeout(timer);
        this.activeRequests--;
        if (this.activeRequests === 0) {
          this.loadingService.hide();
        }
      })
    );
  }
}
