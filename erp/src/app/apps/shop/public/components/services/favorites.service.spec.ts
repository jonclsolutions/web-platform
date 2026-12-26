/**
 * @file favorites.service.spec.ts
 * @path src/app/apps/shop/public/components/services/favorites.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of FavoritesService: adding, taking away, the storage and another tab.
 */

import { TestBed } from '@angular/core/testing';

import { FavoritesService } from './favorites.service';

describe('FavoritesService', () => {
  const create = () => { TestBed.resetTestingModule(); return TestBed.inject(FavoritesService); };
  beforeEach(() => localStorage.removeItem('shop_favorites'));
  afterEach(() => localStorage.removeItem('shop_favorites'));

  /** @description The last added goods are first and stay after a reload. @input 5, 7, 5 again; a new service @output [7, 5]; [7]; [7]; nothing stored when the last one goes */
  it('remembers the goods', () => {
    let service = create();
    service.toggle(5);
    service.toggle(7);
    expect([service.ids(), service.has(5), service.count()]).toEqual([[7, 5], true, 2]);
    service.toggle(5);
    service = create();
    expect(service.ids()).toEqual([7]);
    service.toggle(7);
    expect(localStorage.getItem('shop_favorites')).toBeNull();
  });

  /** @description At most fifty, broken content is an empty list, another tab is followed. @input 51 goods; "{x"; an event of the storage @output 50 with the last one first; []; [3] */
  it('handles long lists, broken content and other tabs', () => {
    let service = create();
    for (let id = 1; id <= 51; id++) service.toggle(id);
    expect([service.count(), service.ids()[0]]).toEqual([50, 51]);
    localStorage.setItem('shop_favorites', '{x');
    service = create();
    expect(service.ids()).toEqual([]);
    localStorage.setItem('shop_favorites', '[3,"a"]');
    window.dispatchEvent(new StorageEvent('storage', { key: 'shop_favorites' }));
    expect(service.ids()).toEqual([3]);
  });
});
