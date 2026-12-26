/**
 * @file legal-guarantee.component.spec.ts
 * @path src/app/apps/shop/public/components/legal-guarantee/legal-guarantee.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of LegalGuaranteeComponent: nothing without an upload, the whole picture with a link to its
 *   largest size, nothing when the file is gone.
 * @dependencies src/testing/public-test-helpers.ts
 */

import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { PublicMediaService } from '../../../../../public/media/public-media.service';
import { createPublicPageContext } from '../../../../../../testing/public-test-helpers';
import { LegalGuaranteeComponent } from './legal-guarantee.component';

describe('LegalGuaranteeComponent', () => {
  let fixture: ComponentFixture<LegalGuaranteeComponent>;
  const media = signal<any>(null);
  const el = () => fixture.nativeElement as HTMLElement;

  beforeEach(() => {
    media.set(null);
    const ctx = createPublicPageContext({ translations: { legal_guarantee: { guarantee_alt: 'EU notice', guarantee_enlarge: 'Full size' } } });
    TestBed.configureTestingModule({ imports: [LegalGuaranteeComponent], providers: [...ctx.providers, { provide: PublicMediaService, useValue: { slot: () => media } }] });
    fixture = TestBed.createComponent(LegalGuaranteeComponent);
    fixture.detectChanges();
  });

  /**
   * @description The notice is shown only when the shop has uploaded it.
   * @input  no medium; a medium in two widths; the file fails to load
   * @output nothing; the picture with its description, the link to the widest file; nothing
   */
  it('shows the uploaded notice', () => {
    expect(el().querySelector('a')).toBeNull();
    media.set({ type: 'image', path: 'media/shop/n-1240.webp', variants: [{ width: 620, path: 'media/shop/n-620.webp' }, { width: 1240, path: 'media/shop/n-1240.webp' }], width: 1240, height: 1754 });
    fixture.detectChanges();
    const image = el().querySelector('img')!;
    expect(image.alt).toBe('EU notice');
    expect(el().querySelector('a')!.getAttribute('href')).toContain('n-1240.webp');
    expect(image.getAttribute('srcset')).toContain('n-620.webp');
    image.dispatchEvent(new Event('error'));
    fixture.detectChanges();
    expect(el().querySelector('a')).toBeNull();
  });
});
