/**
 * @file shop-languages.service.ts
 * @path src/app/apps/shop/admin/shared/shop-languages.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Languages of the shop besides Czech for the forms with translations, also the switched off ones that are being prepared.
 * @dependencies DataHandler (GET languages/shop), ResourceCacheService
 */

import { Injectable, inject } from '@angular/core';
import { Observable, catchError, map, of } from 'rxjs';

import { RowButtonLanguage } from '../../../../admin/components/builders/row-button-builder/row-button';
import { DataHandler } from '../../../../core/services/data-handler.service';
import { ResourceCacheService } from '../../../../core/services/resource-cache.service';

@Injectable({ providedIn: 'root' })
export class ShopLanguagesService {
  private readonly dataHandler = inject(DataHandler);
  private readonly cache = inject(ResourceCacheService);

  /** @description The languages; [] when there are none or they cannot be loaded (the forms then have only the Czech texts). */
  get others$(): Observable<RowButtonLanguage[]> {
    return this.cache.get('shop:languages', () => this.dataHandler.getQuietly<RowButtonLanguage[]>('languages/shop'), 60_000).pipe(
      map(languages => (Array.isArray(languages) ? languages : []).filter(language => language?.code && language.code !== 'cz')),
      catchError(error => {
        console.error('Error loading the languages of the shop:', error);
        return of([]);
      }),
    );
  }
}
