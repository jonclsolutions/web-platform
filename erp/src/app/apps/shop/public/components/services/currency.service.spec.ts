/**
 * @file currency.service.spec.ts
 * @path src/app/apps/shop/public/components/services/currency.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of CurrencyService: the offer of the shop, the remembered choice and a currency that is not offered any more.
 * @dependencies spy PublicDataService; real localStorage (shop_currency)
 */

import { TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { CurrencyService } from './currency.service';
import { PublicDataService } from '../../../../../shared/services/public-data.service';

describe('CurrencyService', () => {
  let api: jasmine.SpyObj<PublicDataService>;

  /** Creates the service; `answer` = the settings of the shop. */
  function create(answer: any): CurrencyService {
    api = jasmine.createSpyObj('PublicDataService', ['get']);
    api.get.and.returnValue(answer);
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({ providers: [{ provide: PublicDataService, useValue: api }] });
    return TestBed.inject(CurrencyService);
  }
  beforeEach(() => localStorage.removeItem('shop_currency'));
  afterEach(() => localStorage.removeItem('shop_currency'));

  /**
   * @description The offer is loaded once, the first currency is used until the visitor chooses another offered one.
   * @input load() ×2 with CZK, EUR; choose USD; choose EUR; a new service.
   * @output one request; CZK; still CZK; EUR; EUR remembered.
   */
  it('remembers the choice', () => {
    const offer = of({ currencies: ['CZK', 'EUR'] });
    let service = create(offer);
    expect(service.current()).toBeNull();
    service.load();
    service.load();
    expect(api.get).toHaveBeenCalledOnceWith('shop/public/settings');
    expect([service.current(), service.chosen()]).toEqual(['CZK', null]);
    expect([service.favorites(), service.cartReminders()]).toEqual([false, false]);
    service.choose('USD');
    expect(service.current()).toBe('CZK');
    service.choose('EUR');
    service = create(offer);
    expect(service.current()).toBe('EUR');
  });

  /**
   * @description A remembered currency the shop does not offer any more is forgotten; a failed load is tried again.
   * @input Stored PLN with the offer EUR; a failing request ×2.
   * @output chosen null and nothing stored; two requests, console.error.
   */
  it('forgets a currency that is not offered', () => {
    localStorage.setItem('shop_currency', 'PLN');
    const service = create(of({ currencies: ['EUR'] }));
    service.load();
    expect([service.chosen(), service.current(), localStorage.getItem('shop_currency')]).toEqual([null, 'EUR', null]);
    spyOn(console, 'error');
    const failing = create(throwError(() => new Error('x')));
    failing.load();
    failing.load();
    expect(api.get).toHaveBeenCalledTimes(2);
    expect(console.error).toHaveBeenCalledTimes(2);
  });

  /** @description The checkout learns whether invoices come by e-mail. @input an answer without the key; with it @output false; true */
  it('knows whether invoices come by e-mail', () => {
    let service = create(of({ currencies: ['CZK'] }));
    service.load();
    expect(service.invoicesByEmail()).toBeFalse();
    service = create(of({ currencies: ['CZK'], invoices_by_email: true }));
    service.load();
    expect(service.invoicesByEmail()).toBeTrue();
  });
});
