/**
 * @file favorites.service.ts
 * @path src/app/apps/shop/public/components/services/favorites.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Favourite goods of the visitor. They stay in this browser and are never sent anywhere with a name - the shop has no accounts of customers.
 */

import { Injectable, computed, signal } from '@angular/core';

/** Key of the storage: ids of the goods, the last added first. */
const STORAGE_KEY = 'shop_favorites';
/** The most of them (the API lists as many by their ids). */
const LIMIT = 50;

/**
 * @description Adds, removes and remembers the favourite goods.
 * @usage `favorites.has(id)`, `favorites.toggle(id)`, `favorites.ids()`.
 */
@Injectable({ providedIn: 'root' })
export class FavoritesService {
  readonly ids = signal<number[]>(FavoritesService.stored());
  readonly count = computed(() => this.ids().length);

  constructor() {
    // Changed in another tab of the browser.
    window.addEventListener('storage', event => {
      if (event.key === STORAGE_KEY || event.key === null) this.ids.set(FavoritesService.stored());
    });
  }

  /** @description Whether goods are among the favourites. */
  has(id: number): boolean {
    return this.ids().includes(id);
  }

  /** @description Adds goods, or takes them away. */
  toggle(id: number): void {
    this.keep(this.has(id) ? this.ids().filter(one => one !== id) : [id, ...this.ids()].slice(0, LIMIT));
  }

  /** @description Stores the list. */
  private keep(ids: number[]): void {
    this.ids.set(ids);
    try {
      ids.length ? localStorage.setItem(STORAGE_KEY, JSON.stringify(ids)) : localStorage.removeItem(STORAGE_KEY);
    } catch { /* a blocked storage: the list lives until the page is closed */ }
  }

  private static stored(): number[] {
    try {
      const ids = JSON.parse(localStorage.getItem(STORAGE_KEY) ?? '[]');
      return Array.isArray(ids) ? ids.filter(id => Number.isInteger(id)).slice(0, LIMIT) : [];
    } catch {
      return [];
    }
  }
}
