/**
 * @file legal-guarantee.component.ts
 * @path src/app/apps/shop/public/components/legal-guarantee/legal-guarantee.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Official harmonised notice about the legal guarantee of conformity (Directive 2011/83/EU, Implementing Regulation (EU)
 *   2025/1960) as the shop uploaded it: whole, in colour, never cropped; a click opens it in full size. Nothing without an upload.
 * @usage <app-legal-guarantee />
 * @dependencies PublicMediaService (slot product.legal_guarantee), translations `legal_guarantee`
 */

import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { BasePublicComponent } from '../../../../../public/base-public.component';
import { mediaSrcset, mediaUrl } from '../../../../../public/media/media.models';
import { PublicMediaService } from '../../../../../public/media/public-media.service';

@Component({
  selector: 'app-legal-guarantee',
  standalone: true,
  templateUrl: './legal-guarantee.component.html',
  styleUrls: ['./legal-guarantee.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class LegalGuaranteeComponent extends BasePublicComponent {
  protected readonly translationKey = 'legal_guarantee';

  private readonly media = inject(PublicMediaService).slot('shop', 'product.legal_guarantee');

  /** Path of a file that could not be loaded - nothing is shown instead of a broken picture. */
  private readonly broken = signal<string | null>(null);

  /** Files of the notice: `src`, `srcset` and the largest one for the full size; null = nothing uploaded. */
  readonly notice = computed(() => {
    const media = this.media();
    if (!media || media.path === this.broken()) return null;
    const largest = media.variants?.at(-1)?.path ?? media.path;
    return { src: mediaUrl(media.path), srcset: mediaSrcset(media) || null, full: mediaUrl(largest), width: media.width, height: media.height };
  });

  /** @description The file is gone from the server. */
  onError(): void {
    this.broken.set(this.media()?.path ?? null);
  }
}
