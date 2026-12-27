/**
 * @file services-more.component.ts
 * @path src/app/apps/web/public/services/services-more/services-more.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The added blocks of the Services page (design 2026-12): proof (the references
 *   highlighted in the admin, at most 3, + client quotes), how the payments go (fixed price, no
 *   deposit; the prices themselves are on the shelf of the page), the project portal (its picture with sample data and three points), monitoring and maintenance (one offer: the application connected to
 *   our JS Servers monitoring), questions about the cooperation (accordion) and team and
 *   technologies. One component, the page places each block by `block`.
 * @note Nothing is invented on the website: a block (or an item) whose texts are empty in the
 *   translations is not shown - quotes, prices, payment steps and answers appear only once the
 *   admin fills them in (translations services.more.*). Projects come from the References data.
 * @dependencies WebContentService, PublicDataService, LocalizationService, WebIconComponent, RevealDirective,
 *   RevealTextDirective, tech-stack.config
 */
import { ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, Input, OnInit, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { RouterLink } from '@angular/router';
import { WebIconComponent } from '../../components/web-icon/web-icon.component';
import { combineLatest } from 'rxjs';
import { WebContentService, localizedText, optionalText } from '../../web-content.service';
import { PublicDataService } from '../../../../../shared/services/public-data.service';
import { LocalizationService } from '../../../../../shared/services/localization.service';
import { RevealDirective } from '../../motion/reveal.directive';
import { RevealTextDirective } from '../../motion/reveal-text.directive';
import { TECH_STACK_ROW_BOTTOM, TECH_STACK_ROW_TOP, TechStackItem } from '../../home/tech-stack.config';

/** Which block to render. */
/** All technologies of the tech-stack config (names and logos). */
const TECH: TechStackItem[] = [...TECH_STACK_ROW_TOP, ...TECH_STACK_ROW_BOTTOM];

/**
 * Layers of the stack in the team block: the key of the label (`services.more.team.layers.*`),
 * the technology names (brand names of the tech-stack config, not translated) and our own
 * products of the layer (product names, not translated; shown with the "own solution" tag).
 */
const TECH_LAYERS: { key: string; names: string[]; own?: string[] }[] = [
  { key: 'ui', names: ['Angular', 'Flutter'] },
  { key: 'backend', names: ['Laravel', 'C#'] },
  { key: 'data', names: ['PostgreSQL', 'SQLite', 'Redis'] },
  { key: 'ops', names: ['Docker', 'Linux', 'Windows', 'Android', 'iOS'] },
  { key: 'monitoring', names: [], own: ['JS Servers'] },
];

/** Logos that are only the written name (the chip would show the name twice): no logo in the chip. */
const WORDMARK_LOGOS = new Set(['iOS']);

/** Big logos in the background of the team band (decoration; names of the tech-stack config). */
const WATERMARK_NAMES = ['Angular', 'Laravel', 'Docker', 'PostgreSQL'];

/** One chip of a layer: name, logo, whether the logo is shown, whether it is our own product. */
interface TechChip {
  name: string;
  logo: string | null;
  mark: boolean;
  own: boolean;
}

/** One layer of the stack with its technologies. */
interface TechLayer {
  key: string;
  items: TechChip[];
}

export type ServicesMoreBlock = 'proof' | 'prices' | 'portal' | 'care' | 'faq' | 'team';

/** One project card of the proof block. */
interface ProjectCard {
  /** URL part of the case study of the reference (the card opens /references/{slug}). */
  slug: string;
  name: string;
  category: string | null;
  description: string;
  image: string | null;
}

/** One quote of a client (texts services.more.proof.quotes). */
interface Quote {
  text: string;
  author: string;
}

/** One step of the payments: what is paid in it and what happens (texts services.more.prices.pay_steps). */
interface PayStep {
  amount: string;
  title: string;
  text: string;
}

/** One point beside the picture of the project portal (texts services.more.portal.points). */
interface PortalPoint {
  title: string;
  text: string;
}

/** One question of the accordion (shown only with an answer). */
interface Question {
  q: string;
  a: string;
  open: boolean;
}

/** Number of project cards in the proof block (= highlighted references at most). */
const PROJECTS_SHOWN = 3;

@Component({
  selector: 'app-services-more',
  standalone: true,
  imports: [RouterLink, WebIconComponent, RevealDirective, RevealTextDirective],
  templateUrl: './services-more.component.html',
  styleUrls: ['../../shared-styles/theme.css', '../../shared-styles/animations.css', './services-more.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ServicesMoreComponent implements OnInit {
  /** The block to render. */
  @Input({ required: true }) block!: ServicesMoreBlock;
  /** Texts of the Services page (translations `services`). */
  @Input() set texts(value: Record<string, any> | null | undefined) {
    this.t = value ?? {};
    this.build();
  }

  /** Texts of the Services page. */
  t: Record<string, any> = {};
  projects: ProjectCard[] = [];
  quotes: Quote[] = [];
  paySteps: PayStep[] = [];
  portalPoints: PortalPoint[] = [];
  /** Places of the numbers 1-3 on the picture of the portal (% of the window; progress, waiting, news). */
  readonly portalMarks = [{ x: 22.4, y: 32.5 }, { x: 42.1, y: 19.5 }, { x: 22.4, y: 62.5 }];
  carePoints: string[] = [];
  questions: Question[] = [];
  /** Technologies by layer (team block): those with a logo in the tech-stack config + our products. */
  readonly layers: TechLayer[] = TECH_LAYERS.map(layer => ({
    key: layer.key,
    items: [
      ...layer.names
        .map(name => TECH.find(item => item.name === name))
        .filter((item): item is TechStackItem => !!item?.logo)
        .map(item => ({ name: item.name, logo: item.logo, mark: !WORDMARK_LOGOS.has(item.name), own: false })),
      ...(layer.own ?? []).map(name => ({ name, logo: null, mark: false, own: true })),
    ],
  })).filter(layer => layer.items.length > 0);
  /** Logos of the band background (only those with a file). */
  readonly watermarks: string[] = WATERMARK_NAMES
    .map(name => TECH.find(item => item.name === name)?.logo)
    .filter((logo): logo is string => !!logo);

  private readonly webContent = inject(WebContentService);
  private readonly publicData = inject(PublicDataService);
  private readonly localization = inject(LocalizationService);
  private readonly cdr = inject(ChangeDetectorRef);
  private readonly destroyRef = inject(DestroyRef);

  /** Texts of the added blocks (services.more). */
  get m(): Record<string, any> {
    return this.t?.['more'] ?? {};
  }

  ngOnInit(): void {
    if (this.block !== 'proof') return;
    combineLatest([this.webContent.references(), this.localization.currentLanguage$])
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe(([references, lang]) => {
        // only the references highlighted in the admin (at most 3) - none = no project cards
        this.projects = (Array.isArray(references) ? references : [])
          .filter(reference => reference?.featured === true)
          .slice(0, PROJECTS_SHOWN)
          .map(reference => ({
          slug: reference.slug ?? '',
          name: localizedText(reference.name, lang),
          category: optionalText(reference.category, lang),
          description: localizedText(reference.description, lang),
          image: reference.image ? this.publicData.getStorageUrl(reference.image) : null,
        }));
        this.cdr.markForCheck();
      });
  }

  /**
   * @description Opens / closes a question (each on its own, like on the home page).
   * @param item The question.
   */
  toggle(item: Question): void {
    item.open = !item.open;
    this.cdr.markForCheck();
  }

  /** Builds the lists from the texts - only filled items. */
  private build(): void {
    const m = this.m;
    const list = (value: unknown): any[] => Array.isArray(value) ? value : [];
    const text = (value: unknown): string => typeof value === 'string' ? value.trim() : '';
    this.quotes = list(m['proof']?.quotes)
      .map(item => ({ text: text(item?.text), author: text(item?.author) }))
      .filter(item => item.text && item.author);
    this.paySteps = list(m['prices']?.pay_steps)
      .map(step => ({ amount: text(step?.amount), title: text(step?.title), text: text(step?.text) }))
      .filter(step => step.amount && step.title);
    this.portalPoints = list(m['portal']?.points)
      .map(point => ({ title: text(point?.title), text: text(point?.text) }))
      .filter(point => point.title);
    this.carePoints = list(m['care']?.points).map(text).filter(Boolean);
    this.questions = list(m['faq']?.items)
      .map(item => ({ q: text(item?.q), a: text(item?.a), open: false }))
      .filter(item => item.q && item.a);
    this.cdr.markForCheck();
  }

  /**
   * @description Layers of the team block that have their label in the texts (a layer without
   *   a label is left out, nothing is shown untranslated).
   * @returns The layers to show.
   */
  shownLayers(): TechLayer[] {
    const labels = this.t?.['more']?.['team']?.['layers'] ?? {};
    return this.layers.filter(layer => !!labels[layer.key]);
  }

  /**
   * @description Number of the technologies (not our own products) in the shown layers - the
   *   figure next to the team text, counted, never typed in the texts.
   * @returns The count.
   */
  techCount(): number {
    return this.shownLayers().reduce((sum, layer) => sum + layer.items.filter(item => !item.own).length, 0);
  }
}
