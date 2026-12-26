/**
 * @file form-refusal.service.ts
 * @path src/app/core/services/form-refusal.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Tells the open form that the API refused to save it: the form stays open with everything that was entered, its button works again
 *   and the reason is shown at the field.
 */

import { HttpErrorResponse } from '@angular/common/http';
import { Injectable } from '@angular/core';
import { Subject } from 'rxjs';

@Injectable({ providedIn: 'root' })
export class FormRefusalService {
  /** The refused savings, one by one. */
  readonly refused$ = new Subject<HttpErrorResponse>();

  /**
   * @description Reports a refused saving.
   * @param error Answer of the API (or a lost connection).
   */
  refused(error: HttpErrorResponse): void {
    this.refused$.next(error);
  }
}
