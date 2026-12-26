/**
 * @file catalog.component.spec.ts
 * @path src/app/apps/shop/public/catalog/catalog.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of CatalogComponent: categories and goods on start, choices kept in the address, sorting, the tree of
 *   categories, an error that differs from "nothing found", another currency.
 * @dependencies
 * - createPublicPageContext; ShopPublicService spy.
 */

import { ComponentFixture, TestBed, fakeAsync, tick } from '@angular/core/testing';
import { Router, convertToParamMap, ActivatedRoute } from '@angular/router';
import { BehaviorSubject, of, throwError } from 'rxjs';

import { CatalogComponent } from './catalog.component';
import { CurrencyService } from '../components/services/currency.service';
import { ShopPublicService } from '../components/services/public-data.service';
import { SeoService } from '../../../../shared/services/seo.service';
import { PageTitleStrategy } from '../../../../shared/services/page-title.strategy.service';
import { createPublicPageContext } from '../../../../../testing/public-test-helpers';

describe('CatalogComponent', () => {
  let fixture: ComponentFixture<CatalogComponent>;
  let page: CatalogComponent;
  let shop: jasmine.SpyObj<ShopPublicService>;
  let query$: BehaviorSubject<any>;
  let navigate: jasmine.Spy;
  const products = { data: [{ id: 1, name: 'Mug', slug: 'mug', stock_quantity: 3, prices: { price_with_vat: 10 }, images: [] }], meta: { total: 31, last_page: 3, per_page: 15, current_page: 1 } };
  let attributes: any[] = [];
  const texts = { results: 'Found: {count}', load_failed: 'Not loaded', retry: 'Again', empty_state: 'Nothing', category_gone: 'No such category', sort_match: 'Best match', sort_newest: 'Newest' };
  const el = () => fixture.nativeElement as HTMLElement;
  const lastRequest = () => shop.getProducts.calls.mostRecent().args[0];

  /** Creates the page with the given service answers and address; navigations change the address. */
  function create(categories: any = of([{ id: 1, name: 'Cups', slug: 'cups', description: 'For tea' }]), list: any = of(products), query: Record<string, string> = {}): void {
    shop = jasmine.createSpyObj('ShopPublicService', ['getCategories', 'getProducts', 'getAttributes']);
    shop.getAttributes.and.returnValue(of(attributes));
    shop.getCategories.and.returnValue(categories);
    shop.getProducts.and.returnValue(list);
    query$ = new BehaviorSubject(convertToParamMap(query));
    const ctx = createPublicPageContext({ translations: { catalog: texts, product_card: {} } });
    TestBed.configureTestingModule({ imports: [CatalogComponent], providers: [...ctx.providers, { provide: ShopPublicService, useValue: shop }, { provide: ActivatedRoute, useValue: { queryParamMap: query$, snapshot: {} } }] });
    navigate = spyOn(TestBed.inject(Router), 'navigate').and.callFake((_: any, extras: any) => {
      query$.next(convertToParamMap(Object.fromEntries(Object.entries(extras.queryParams).filter(([, value]) => value !== null).map(([key, value]) => [key, String(value)]))));
      return Promise.resolve(true);
    });
    fixture = TestBed.createComponent(CatalogComponent);
    page = fixture.componentInstance;
    fixture.detectChanges();
  }

  /**
   * @description Start without choices: categories, the newest goods, their number and cards.
   * @input default answers
   * @output one request for page 1 by the date; total 31, pages 3; 'Mug' and the number rendered
   */
  it('loads the categories and the first page', () => {
    create();
    expect(shop.getProducts).toHaveBeenCalledOnceWith({ page: 1, per_page: 15, search: '', category: '', values: '', price_from: null, price_to: null, sort_by: 'created_at', sort_direction: 'desc' });
    expect([page.totalItems(), page.totalPages(), page.isLoading()]).toEqual([31, 3, false]);
    expect(el().textContent).toContain('Mug');
    expect(el().querySelector('.results')!.textContent).toBe('Found: 31');
    expect(el().querySelectorAll('.product-card a').length).toBe(1);
  });

  /**
   * @description The address decides: a link or Back shows the same goods; nonsense in it is ignored.
   * @input ?search=mug&category=cups&sort=price-desc&page=2; then ?category=x&sort=y&page=-3
   * @output the request of the choices; the default one, the category as it is (the API finds nothing)
   */
  it('reads the choices from the address', () => {
    create(undefined, undefined, { search: 'mug', category: 'cups', sort: 'price-desc', page: '2' });
    expect(lastRequest()).toEqual({ page: 2, per_page: 15, search: 'mug', category: 'cups', values: '', price_from: null, price_to: null, sort_by: 'price', sort_direction: 'desc' });
    query$.next(convertToParamMap({ category: 'x', sort: 'y', page: '-3' }));
    expect(lastRequest()).toEqual({ page: 1, per_page: 15, search: '', category: 'x', values: '', price_from: null, price_to: null, sort_by: 'created_at', sort_direction: 'desc' });
  });

  /**
   * @description A search shows the best matches first until another sorting is chosen; the newest first is then a choice of its own, which means
   *   nothing without a search.
   * @input  ?search=mug; + sort=newest; only sort=newest
   * @output match and "Best match"; created_at; created_at with the default choice
   */
  it('sorts a search by the match', () => {
    create(undefined, undefined, { search: 'mug' });
    expect(lastRequest().sort_by).toBe('match');
    expect(el().querySelector('select[name="sort"] option')!.textContent).toBe('Best match');
    query$.next(convertToParamMap({ search: 'mug', sort: 'newest' }));
    expect([lastRequest().sort_by, page.filters.sort]).toEqual(['created_at', 'newest']);
    query$.next(convertToParamMap({ sort: 'newest' }));
    expect([lastRequest().sort_by, page.filters.sort]).toEqual(['created_at', '']);
  });

  /**
   * @description Old links: the address a category had before and a page behind the last one lead to the present ones, Back does not return to them;
   *   a category that is gone is told and not listed by search engines.
   * @input  ?category=mugs answered with category cups; ?page=99 of 3; ?category=x answered with null, then all goods
   * @output replaced by cups; by page 3; the text, noindex; no category and no text
   */
  it('corrects old links', () => {
    const answer = (meta: any, data = products.data) => of({ data, meta: { ...products.meta, ...meta } });
    create(undefined, answer({ category: 'cups' }), { category: 'mugs' });
    expect([navigate.calls.mostRecent().args[1].replaceUrl, page.filters.category, page.isLoading()]).toEqual([true, 'cups', false]);
    shop.getProducts.and.returnValue(answer({}));
    query$.next(convertToParamMap({ page: '99' }));
    expect([navigate.calls.mostRecent().args[1].replaceUrl, page.filters.page, page.isLoading()]).toEqual([true, 3, false]);

    const seo = spyOn(TestBed.inject(SeoService), 'describePage');
    shop.getProducts.and.returnValue(answer({ category: null, total: 0, last_page: 1 }, []));
    query$.next(convertToParamMap({ category: 'x' }));
    fixture.detectChanges();
    expect(el().querySelector('.empty-state')!.textContent).toContain('No such category');
    expect(seo.calls.mostRecent().args[0]!.noindex).toBeTrue();
    shop.getProducts.and.returnValue(answer({}));
    el().querySelector<HTMLButtonElement>('.empty-state button')!.click();
    expect([page.filters.category, page.unknownCategory()]).toEqual(['', false]);
  });

  /**
   * @description The chosen category names the page and the tab and shows its description; a link with its id works too.
   * @input ?category=1 (an older link); then no category
   * @output heading 'Cups', 'For tea', 'cups' chosen, the tab named; the heading of the catalogue, the tab without a name
   */
  it('shows the chosen category', fakeAsync(() => {
    create(undefined, undefined, { category: '1' });
    tick();
    fixture.detectChanges();
    expect(el().querySelector('h1')!.textContent).toBe('Cups');
    expect(el().querySelector('.category-description')!.textContent).toBe('For tea');
    expect(page.chosenCategory!.slug).toBe('cups');
    const strategy = Object.create(PageTitleStrategy.prototype);
    strategy.setSubject = jasmine.createSpy('setSubject');
    (page as any).titleStrategy = strategy;
    query$.next(convertToParamMap({ category: 'cups' }));
    expect(strategy.setSubject).toHaveBeenCalledWith('Cups', '/shop/catalog');
    query$.next(convertToParamMap({}));
    expect(strategy.setSubject).toHaveBeenCalledWith(null, '/shop/catalog');
    page.ngOnDestroy();
    expect(strategy.setSubject).toHaveBeenCalledWith(null, '');
    expect(page.chosenCategory).toBeUndefined();
  }));

  /**
   * @description Tiles of the level below the chosen category, only when one of them has an image; none for a search.
   * @input Cups (image) > Tea cups, Books; no choice; cups; a search; an unknown category
   * @output links Cups with the image and Books with a placeholder; no tiles ×3
   */
  it('shows the categories as tiles', fakeAsync(() => {
    create(of([{ id: 1, name: 'Cups', slug: 'cups', image_url: '/storage/categories/a.webp' }, { id: 2, name: 'Tea cups', slug: 'tea', parent_id: 1 }, { id: 3, name: 'Books', slug: 'books', parent_id: null }]));
    tick();
    fixture.detectChanges();
    expect(Array.from(el().querySelectorAll('.category-tiles a')).map(a => a.textContent!.trim())).toEqual(['Cups', 'Books']);
    expect(el().querySelectorAll('.category-tiles img').length).toBe(1);
    expect(el().querySelectorAll('.tile-placeholder').length).toBe(1);
    for (const query of [{ category: 'cups' }, { search: 'mug' }, { category: 'x' }]) {
      query$.next(convertToParamMap(query));
      expect(page.tiles).toEqual([]);
    }
  }));

  /**
   * @description A choice goes into the address and starts from the first page; paging keeps the choices; clearing keeps the sorting.
   * @input page 3; search ' mug ' and sorting by the price; clear
   * @output page in the address; {search, sort} without the page; only the sorting
   */
  it('writes the choices into the address', () => {
    create();
    page.onPageChange(3);
    expect(navigate.calls.mostRecent().args[1].queryParams).toEqual({ search: null, category: null, values: null, price_from: null, price_to: null, sort: null, page: 3 });
    page.filters.search = ' mug ';
    page.filters.sort = 'price';
    page.applyFilters();
    expect(navigate.calls.mostRecent().args[1].queryParams).toEqual({ search: 'mug', category: null, values: null, price_from: null, price_to: null, sort: 'price', page: null });
    expect(lastRequest()).toEqual(jasmine.objectContaining({ page: 1, search: 'mug', sort_by: 'price', sort_direction: 'asc' }));
    page.clearFilters();
    expect(navigate.calls.mostRecent().args[1].queryParams).toEqual({ search: null, category: null, values: null, price_from: null, price_to: null, sort: 'price', page: null });
  });

  /**
   * @description The goods are filtered by the values of their variants: the choice is in the address, the lists follow the category and the search.
   * @input ?values=3,x,-1; the value 4 ticked, 3 unticked; another category; a click elsewhere
   * @output the request with 3; 3,4 and then 4 in the address; no values, the attributes of the category; the open list closed
   */
  it('filters by the values of the attributes', fakeAsync(() => {
    attributes = [{ id: 1, name: 'Colour', values: [{ id: 3, name: 'Black' }, { id: 4, name: 'White' }] }];
    create(undefined, undefined, { values: '3,x,-1' });
    tick();
    fixture.detectChanges();
    expect(lastRequest().values).toBe('3');
    const list = el().querySelector<HTMLDetailsElement>('.filter-values')!;
    expect(list.querySelector('summary')!.textContent).toBe('Colour (1)');
    page.toggleValue(4);
    expect(navigate.calls.mostRecent().args[1].queryParams).toEqual({ search: null, category: null, values: '3,4', price_from: null, price_to: null, sort: null, page: null });
    page.toggleValue(3);
    expect(lastRequest().values).toBe('4');
    expect(shop.getAttributes).toHaveBeenCalledTimes(1);
    page.chooseCategory('cups');
    expect(lastRequest().values).toBe('');
    expect(shop.getAttributes.calls.mostRecent().args[0]).toEqual({ category: 'cups', search: '', values: '' });
    list.open = true;
    list.querySelector<HTMLElement>('label')!.click();
    expect(list.open).toBeTrue();
    document.body.click();
    expect(list.open).toBeFalse();
    attributes = [];
  }));

  /**
   * @description The controls of the page: every field has a name, a change of the category loads at once.
   * @input the category chosen in the select
   * @output no field without a name; category cups in the address
   */
  it('has named controls', fakeAsync(() => {
    create();
    tick();
    const fields = [...el().querySelectorAll<HTMLElement>('input, select')];
    expect(fields.length).toBe(5);
    const select = el().querySelector<HTMLSelectElement>('select[name=category]')!;
    select.value = 'cups';
    select.dispatchEvent(new Event('change'));
    expect(navigate.calls.mostRecent().args[1].queryParams.category).toBe('cups');
  }));

  /**
   * @description Categories follow the tree; one whose parent is missing stays on the first level.
   * @input Clothes > Shirts > Kids, Books, an orphan
   * @output indented labels in the order of the tree
   */
  it('shows the tree of categories', () => {
    create(of([{ id: 1, name: 'Clothes' }, { id: 4, name: 'Books' }, { id: 2, name: 'Shirts', parent_id: 1 }, { id: 3, name: 'Kids', parent_id: 2 }, { id: 5, name: 'Orphan', parent_id: 99 }]));
    expect(page.categoryChoices().map(c => c.label)).toEqual(['Clothes', '\u2013 Shirts', '\u2013 \u2013 Kids', 'Books', 'Orphan']);
  });

  /**
   * @description A failed request is not an empty catalogue: the page says so and offers to try again.
   * @input both requests fail; then the goods arrive
   * @output the error without "nothing found"; after the button the goods
   */
  it('tells an error from an empty catalogue', () => {
    spyOn(console, 'error');
    create(throwError(() => new Error('x')), throwError(() => new Error('y')));
    expect(console.error).toHaveBeenCalledTimes(2);
    expect(el().textContent).toContain('Not loaded');
    expect(el().textContent).not.toContain('Nothing');
    shop.getProducts.and.returnValue(of({ data: [] } as any));
    el().querySelector<HTMLButtonElement>('.empty-state button')!.click();
    fixture.detectChanges();
    expect(el().textContent).toContain('Nothing');
    expect(page.failed()).toBeFalse();
  });

  /**
   * @description Another currency loads the goods again from the first page (only the ones sold in it).
   * @input page 3 and CZK; the first page and PLN
   * @output one more request for page 1 each time
   */
  it('reloads for another currency', () => {
    create();
    page.onPageChange(3);
    for (const currency of ['CZK', 'PLN']) {
      const before = shop.getProducts.calls.count();
      TestBed.inject(CurrencyService).chosen.set(currency);
      fixture.detectChanges();
      expect([shop.getProducts.calls.count(), lastRequest().page]).toEqual([before + 1, 1]);
    }
  });

  /**
   * @description The range of prices is in the address and goes to the API; entered the other way round it is turned, nonsense is left out.
   * @input  address price_from=10&price_to=x; 50 to 20; everything canceled
   * @output 10 and nothing; 20 to 50 in the request; both gone
   */
  it('filters by the price', () => {
    create(undefined, undefined, { price_from: '10', price_to: 'x' });
    expect([lastRequest().price_from, lastRequest().price_to]).toEqual([10, null]);
    page.filters.priceFrom = 50;
    page.filters.priceTo = 20;
    page.applyPrice();
    expect([lastRequest().price_from, lastRequest().price_to]).toEqual([20, 50]);
    page.clearFilters();
    expect([lastRequest().price_from, lastRequest().price_to]).toEqual([null, null]);
  });

  /**
   * @description Every category and page of the list is a page of its own for search engines; filters are not, a search is not listed.
   * @input  category cups with a filter and a sorting; its second page; a search
   * @output query "category=cups" with the name and the text; "category=cups&page=2"; noindex
   */
  it('describes the category for search engines', () => {
    const seo = spyOn(SeoService.prototype, 'describePage');
    const last = () => seo.calls.mostRecent().args[0]!;
    create(undefined, undefined, { category: 'cups', values: '3', sort: 'price' });
    expect([last().path, last().query, last().title, last().description, last().noindex]).toEqual(['/shop/catalog', 'category=cups', 'Cups', 'For tea', false]);
    page.onPageChange(2);
    expect(last().query).toBe('category=cups&page=2');
    page.clearFilters();
    page.filters.search = 'mug';
    page.applyFilters();
    expect([last().query, last().noindex]).toEqual(['', true]);
    fixture.destroy();
    expect(seo.calls.mostRecent().args[0]).toBeNull();
  });
});
