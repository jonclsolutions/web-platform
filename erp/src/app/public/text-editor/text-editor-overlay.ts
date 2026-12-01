/**
 * @file text-editor-overlay.ts
 * @path src/app/public/text-editor/text-editor-overlay.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Overlay of the website in the visual text editor: finds the marked texts of the
 *   rendered page (text-editor-markers), outlines them (translations red, content of the admin
 *   blue, a text missing in the language orange - 'Cannot load text' in its place), shows the
 *   key of the text under the pointer and of the selected one, selects a text
 *   on a click (a link is not followed; other controls - an accordion, tabs - still work), outlines
 *   the images / videos the admin may change (media slots, green - `[data-jsw-media]`) and
 *   selects them on a click, and
 *   keeps the page from leaving the editor (forms are not
 *   sent, external links / new tabs are not opened). The page itself is never changed: the
 *   outlines are drawn in their own layer (a shadow root above the page).
 * @usage `new TextEditorOverlay(document, host).start()` - PublicTextEditorService, outside Angular.
 * @dependencies text-editor-markers, language-url (path and language of the URL)
 * @note Rescans on changes of the page (MutationObserver, debounced), redraws on scroll / resize
 *   and in a short interval (animations move texts without changing the DOM).
 * @note Cost: the texts are measured once per change (scroll, resize, scan, the interval) - the
 *   pointer moving over the page uses that measure; the layer is rebuilt only when what it shows
 *   changed; the interval does nothing while the page is not visible (another tab).
 */

import { FoundMark, hasMarks, scanMarks, stripMarks } from './text-editor-markers';
import { TextEditorContentSection, TextEditorHiddenText, TextEditorMediaKey, TextEditorShortcut } from './text-editor-protocol';
import { MEDIA_SLOT_ATTRIBUTE } from '../media/media.models';
import { splitLanguagePrefix } from '../../shared/utils/language-url';
import { TEXT_EDITOR_BANNERS_PATH, isBannersQuery } from './text-editor-protocol';

/** Entry of a mark: a translation key or a section of the content. */
export type TextEditorEntry =
  | { kind: 'text'; key: string; missing?: boolean }
  | { kind: 'content'; section: TextEditorContentSection; missing?: boolean }
  /** An image / a video the admin may change (element `[data-jsw-media]`, green). */
  | { kind: 'media'; key: TextEditorMediaKey; missing?: boolean };

/** What the overlay needs from its owner. */
export interface TextEditorOverlayHost {
  /** Entry of a number found in a mark. */
  entry(index: number): TextEditorEntry | undefined;
  /** Hover label of content of a section ("FAQ - edit in the FAQ part"). */
  contentLabel(section: TextEditorContentSection): string;
  /** Prefix of the label of a missing text ("Chybí"). */
  missingLabel(): string;
  /** A text was clicked. */
  onSelect(key: string): void;
  /** Content was clicked. */
  onContent(section: TextEditorContentSection): void;
  /** Hover label of a medium ("Obrázek · web:home.hero"). */
  mediaLabel?(key: TextEditorMediaKey): string;
  /** A medium was clicked. */
  onMedia?(key: TextEditorMediaKey): void;
  /** The page shows other texts than before. */
  onScan(scan: { path: string; lang: string | null; title: string; visible: string[]; missing: string[]; hidden: TextEditorHiddenText[]; media: TextEditorMediaKey[] }): void;
  /** A shortcut of the editor was pressed in the page (Ctrl/Cmd+S, Esc). */
  onKey(key: TextEditorShortcut): void;
}

/** One marked text on the page. */
interface OverlayItem {
  entry: TextEditorEntry;
  /** The text in the page; null for the placeholder of an empty field (`placeholder`). */
  range: Range | null;
  /** The placeholder of a form field (`placeholder`): outlined around the field while it is empty. */
  placeholder?: boolean;
  /** Smallest element holding the whole text. */
  element: Element;
  /** Its ancestors that clip their content (overflow) - a collapsed answer is out of sight. */
  clippers: Element[];
  /** Last measured box (viewport coordinates). */
  rect: DOMRect | null;
  /** Covered by a fixed layer of the page (an open mobile menu, a bar) - not outlined, not hit. */
  covered?: boolean;
}

/** Events that would use a field of a form (focus by the pointer, typing, pasting, dropping). */
const FIELD_EVENTS = ['mousedown', 'pointerdown', 'touchstart', 'beforeinput', 'paste', 'drop', 'dragover'];

/** Attributes whose texts are listed as "not visible". */
const TEXT_ATTRIBUTES = ['placeholder', 'title', 'aria-label', 'alt', 'value', 'content'];
/** Attributes whose change may show / hide texts (rescan). */
const WATCHED_ATTRIBUTES = [...TEXT_ATTRIBUTES, 'hidden', 'open', 'aria-expanded'];
/** Space between a text and its outline (px). */
const OUTLINE_GAP = 3;
/** Smallest distance of a key label from the edge of the screen (px). */
const LABEL_MARGIN = 2;
/** Redraw interval for texts moved by animations (ms). */
const REDRAW_INTERVAL_MS = 200;
/** Delay of a rescan after a change of the page (ms). */
const RESCAN_DELAY_MS = 80;
/** Rescan after a click (ms) - CSS transitions of opened / closed parts. */
const CLICK_RESCAN_MS = 350;
/** Class of the root element while the pointer is over a text (pointer cursor). */
const HOVER_CLASS = 'jsw-text-editor-hover';

/** Styles of the layer (inside its shadow root - the page CSS does not reach it). */
const LAYER_CSS = `
:host { all: initial; }
.b { position: absolute; box-sizing: border-box; border: 1.5px dashed rgba(239, 68, 68, 0.9); border-radius: 4px; pointer-events: none; }
.b.c { border-color: rgba(59, 130, 246, 0.9); }
.b.h { border-style: solid; }
.b.s { border: 2.5px solid #ef4444; background: rgba(239, 68, 68, 0.12); }
.l { position: absolute; max-width: 60vw; overflow: hidden; text-overflow: ellipsis; padding: 0 6px; border-radius: 4px; background: #ef4444; color: #fff; font: 600 11px/18px ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; white-space: nowrap; pointer-events: none; }
.l.c { background: #3b82f6; font-family: system-ui, -apple-system, 'Segoe UI', sans-serif; }
.b.m { border-color: #f97316; background: rgba(249, 115, 22, 0.2); }
.b.m.s { border: 2.5px solid #f97316; background: rgba(249, 115, 22, 0.3); }
.l.m { background: #ea580c; }
.b.g { border-color: rgba(16, 185, 129, 0.95); }
.b.g.s { border: 2.5px solid #10b981; background: rgba(16, 185, 129, 0.12); }
.l.g { background: #059669; font-family: system-ui, -apple-system, 'Segoe UI', sans-serif; }
`;

export class TextEditorOverlay {
  private items: OverlayItem[] = [];
  private hovered: OverlayItem | null = null;
  private selectedKey: string | null = null;
  /** Medium selected in the admin (`web:home.hero`). */
  private selectedMedia: TextEditorMediaKey | null = null;
  private lastScan = '';

  private root: HTMLElement | null = null;
  private layer: HTMLElement | null = null;
  private globalStyle: HTMLStyleElement | null = null;
  private observer: MutationObserver | null = null;
  private rescanTimer: ReturnType<typeof setTimeout> | null = null;
  private redrawTimer: ReturnType<typeof setInterval> | null = null;
  private frame = 0;
  /** The measured boxes may be out of date (scroll, resize, a change, the interval). */
  private stale = true;
  /** What the layer shows (to skip rebuilding the same outlines). */
  private drawn = '';

  /** The pointer moves: the text under it from the last measure (no measuring on every move). */
  private readonly onMove = (event: MouseEvent) => {
    this.ensureMeasured();
    this.hover(this.textAt(event.clientX, event.clientY));
  };
  private readonly onLeave = () => this.hover(null);
  private readonly onClick = (event: MouseEvent) => this.click(event);
  private readonly onAuxClick = (event: MouseEvent) => this.blockLeaving(event);
  private readonly onSubmit = (event: Event) => { event.preventDefault(); event.stopImmediatePropagation(); };
  private readonly onKeyDown = (event: KeyboardEvent) => { this.shortcut(event); this.blockField(event); };
  /** Fields of the forms are not used in the editor: no focus, typing, pasting or dropping files. */
  private readonly onFieldEvent = (event: Event) => this.blockField(event);
  private readonly onFocusIn = (event: FocusEvent) => {
    if (this.isFormField(event.target)) (event.target as HTMLElement).blur();
  };
  private readonly onViewportChange = () => {
    this.stale = true;
    this.scheduleRedraw();
  };

  constructor(private readonly doc: Document, private readonly host: TextEditorOverlayHost) {}

  /** @description Creates the layer, starts listening and scans the page. */
  start(): void {
    if (this.root) return;
    const win = this.doc.defaultView!;
    this.root = this.doc.createElement('jsw-text-editor-layer');
    this.root.style.cssText = 'position:fixed;inset:0;pointer-events:none;z-index:2147483000;display:block;';
    const shadow = this.root.attachShadow({ mode: 'open' });
    const style = this.doc.createElement('style');
    style.textContent = LAYER_CSS;
    this.layer = this.doc.createElement('div');
    shadow.append(style, this.layer);
    // Outside <body>: the scans and the observer of the page never see the layer.
    this.doc.documentElement.appendChild(this.root);

    this.globalStyle = this.doc.createElement('style');
    this.globalStyle.textContent = `html.${HOVER_CLASS}, html.${HOVER_CLASS} * { cursor: pointer !important; }`;
    this.doc.head.appendChild(this.globalStyle);

    win.addEventListener('mousemove', this.onMove, true);
    this.doc.documentElement.addEventListener('mouseleave', this.onLeave);
    win.addEventListener('click', this.onClick, true);
    win.addEventListener('auxclick', this.onAuxClick, true);
    win.addEventListener('submit', this.onSubmit, true);
    win.addEventListener('keydown', this.onKeyDown, true);
    // not passive: a touch / drop on a field must be stoppable
    for (const type of FIELD_EVENTS) win.addEventListener(type, this.onFieldEvent, { capture: true, passive: false });
    win.addEventListener('focusin', this.onFocusIn, true);
    win.addEventListener('scroll', this.onViewportChange, { capture: true, passive: true });
    win.addEventListener('resize', this.onViewportChange);

    this.observer = new MutationObserver(() => this.scheduleScan());
    this.observer.observe(this.doc.body, { childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: WATCHED_ATTRIBUTES });
    // the browser title and the meta description arrive later (page titles) - report them too
    this.observer.observe(this.doc.head, { childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: ['content'] });
    this.redrawTimer = setInterval(() => this.tick(), REDRAW_INTERVAL_MS);
    this.scan();
  }

  /** @description Removes the layer and every listener. */
  stop(): void {
    if (!this.root) return;
    const win = this.doc.defaultView!;
    win.removeEventListener('mousemove', this.onMove, true);
    this.doc.documentElement.removeEventListener('mouseleave', this.onLeave);
    win.removeEventListener('click', this.onClick, true);
    win.removeEventListener('auxclick', this.onAuxClick, true);
    win.removeEventListener('submit', this.onSubmit, true);
    win.removeEventListener('keydown', this.onKeyDown, true);
    for (const type of FIELD_EVENTS) win.removeEventListener(type, this.onFieldEvent, true);
    win.removeEventListener('focusin', this.onFocusIn, true);
    win.removeEventListener('scroll', this.onViewportChange, true);
    win.removeEventListener('resize', this.onViewportChange);
    this.observer?.disconnect();
    if (this.rescanTimer) clearTimeout(this.rescanTimer);
    this.rescanTimer = null;
    if (this.redrawTimer) clearInterval(this.redrawTimer);
    cancelAnimationFrame(this.frame);
    this.doc.documentElement.classList.remove(HOVER_CLASS);
    this.globalStyle?.remove();
    this.root.remove();
    this.root = this.layer = this.globalStyle = null;
    this.items = [];
    this.hovered = null;
    this.drawn = '';
    this.lastScan = '';
    this.stale = true;
  }

  /**
   * @description Highlights the texts of a key (the admin picked it in its panel).
   * @param key Translation key, null = nothing.
   * @param reveal Scroll the page to the first of them when it is out of sight.
   */
  select(key: string | null, reveal: boolean): void {
    this.selectedKey = key;
    this.stale = true;
    if (reveal && key) {
      this.measure();
      const item = this.items.find(i => i.entry.kind === 'text' && i.entry.key === key && this.isShown(i.rect));
      const view = this.doc.defaultView!;
      if (item?.rect && (item.rect.bottom < 0 || item.rect.top > view.innerHeight)) {
        item.element.scrollIntoView({ block: 'center' });
      }
    }
    this.redraw();
  }

  /**
   * @description Highlights a medium (the admin shows it in its panel).
   * @param key Medium (`web:home.hero`), null = nothing.
   */
  selectMedia(key: TextEditorMediaKey | null): void {
    this.selectedMedia = key;
    this.stale = true;
    this.redraw();
  }

  /**
   * @description Finds every marked text of the page (and of its text attributes), reports what
   *   the page shows when it changed and redraws.
   */
  scan(): void {
    this.items = this.collectItems();
    if (this.hovered && !this.items.includes(this.hovered)) {
      this.hovered = null;
    }
    this.measure();
    this.report();
    this.redraw();
  }

  /**
   * @description Marked text at a point of the viewport - the smallest one containing it.
   * @param x Client X.
   * @param y Client Y.
   * @returns The text, null outside every text.
   */
  hit(x: number, y: number): OverlayItem | null {
    this.measure();
    return this.textAt(x, y);
  }

  /**
   * @description Marked text at a point by the last measure.
   * @param x Client X.
   * @param y Client Y.
   * @returns The smallest text containing the point, null outside every text.
   */
  private textAt(x: number, y: number): OverlayItem | null {
    let best: OverlayItem | null = null;
    let bestArea = Infinity;
    for (const item of this.items) {
      const r = item.rect;
      if (!this.isShown(r) || item.covered) continue;
      if (x < r!.left - OUTLINE_GAP || x > r!.right + OUTLINE_GAP || y < r!.top - OUTLINE_GAP || y > r!.bottom + OUTLINE_GAP) continue;
      const area = r!.width * r!.height;
      if (area < bestArea) {
        best = item;
        bestArea = area;
      }
    }
    return best;
  }

  /** @description Texts of the page (tests, owner). */
  get count(): number {
    return this.items.length;
  }

  // ── Scanning ─────────────────────────────────────────────────

  /** @returns The marked texts of the body in document order (a text may span several nodes). */
  private collectItems(): OverlayItem[] {
    const items: OverlayItem[] = [];
    const open: { mark: FoundMark; node: Text }[] = [];
    const walker = this.doc.createTreeWalker(this.doc.body, NodeFilter.SHOW_TEXT, {
      acceptNode: node => /[⁡⁣⁤]/.test((node as Text).data) ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_REJECT,
    });
    let node: Text | null;
    while ((node = walker.nextNode() as Text | null)) {
      for (const mark of scanMarks(node.data)) {
        if (mark.type === 'start') {
          open.push({ mark, node });
          continue;
        }
        const start = open.pop();
        if (!start) continue;
        const entry = this.host.entry(start.mark.index!);
        if (!entry) continue;
        const range = this.doc.createRange();
        range.setStart(start.node, start.mark.offset);
        range.setEnd(node, mark.offset + mark.length);
        const common = range.commonAncestorContainer;
        const element = common.nodeType === Node.ELEMENT_NODE ? common as Element : common.parentElement;
        if (element) {
          items.push({ entry, range, element, clippers: this.clippersOf(element), rect: null });
        }
      }
    }
    // placeholders of the form fields: clicked on the page like a text (contact, job application…)
    this.doc.body.querySelectorAll('input[placeholder], textarea[placeholder]').forEach(field => {
      const mark = scanMarks(field.getAttribute('placeholder') ?? '').find(m => m.type === 'start');
      const entry = mark ? this.host.entry(mark.index!) : undefined;
      if (entry?.kind === 'text') {
        items.push({ entry, range: null, element: field, clippers: this.clippersOf(field.parentElement ?? field), rect: null, placeholder: true });
      }
    });
    // images / videos the admin may change (media slots): the element is the box
    this.doc.body.querySelectorAll(`[${MEDIA_SLOT_ATTRIBUTE}]`).forEach(element => {
      const key = element.getAttribute(MEDIA_SLOT_ATTRIBUTE);
      if (key) {
        items.push({ entry: { kind: 'media', key }, range: null, element, clippers: this.clippersOf(element.parentElement ?? element), rect: null });
      }
    });
    return items;
  }

  /**
   * @param element Element of a text.
   * @returns It and its ancestors (up to the body) that clip their content.
   */
  private clippersOf(element: Element): Element[] {
    const view = this.doc.defaultView!;
    const clippers: Element[] = [];
    for (let node: Element | null = element; node && node !== this.doc.body; node = node.parentElement) {
      const style = view.getComputedStyle(node);
      if (style.overflowX !== 'visible' || style.overflowY !== 'visible') {
        clippers.push(node);
      }
    }
    return clippers;
  }

  /** @returns Keys of the text attributes of the page (also the head: meta description…). */
  private attributeTexts(): TextEditorHiddenText[] {
    const found: TextEditorHiddenText[] = [];
    const selector = TEXT_ATTRIBUTES.map(name => `[${name}]`).join(',');
    this.doc.documentElement.querySelectorAll(selector).forEach(element => {
      for (const name of TEXT_ATTRIBUTES) {
        const value = element.getAttribute(name);
        if (!hasMarks(value)) continue;
        for (const mark of scanMarks(value!)) {
          const entry = mark.type === 'start' ? this.host.entry(mark.index!) : undefined;
          if (entry?.kind === 'text') {
            found.push({ key: entry.key, where: name });
          }
        }
      }
    });
    return found;
  }

  /** @description Sends what the page shows when it differs from the last report. */
  private report(): void {
    const visible = new Set<string>();
    const missing = new Set<string>();
    const media = new Set<TextEditorMediaKey>();
    const hidden = new Map<string, TextEditorHiddenText>();
    for (const item of this.items) {
      if (item.entry.kind === 'media') {
        media.add(item.entry.key);
        continue;
      }
      if (item.entry.kind !== 'text') continue;
      if (this.isShown(item.rect)) {
        visible.add(item.entry.key);
        if (item.entry.missing) missing.add(item.entry.key);
      } else {
        // an option of a drop-down list is never drawn on the page itself; a placeholder of a
        // filled field is listed as its attribute
        const where = item.placeholder ? 'placeholder' : item.element.closest('option, select, datalist') ? 'option' : 'hidden';
        hidden.set(`${item.entry.key}|${where === 'placeholder' ? 'placeholder' : 'hidden'}`, { key: item.entry.key, where });
      }
    }
    for (const text of this.attributeTexts()) {
      hidden.set(`${text.key}|${text.where}`, text);
    }
    for (const key of visible) {
      hidden.delete(`${key}|hidden`);
      hidden.delete(`${key}|placeholder`);
    }
    const location = this.doc.defaultView!.location;
    const { language, path } = splitLanguagePrefix(location.pathname);
    const scan = {
      // the page "Lišta cookies a nabídka jazyka" of the editor is the home page with its query
      path: path === '/' && isBannersQuery(location.search) ? TEXT_EDITOR_BANNERS_PATH : path,
      // the admin checks the page shows the language of the editor
      lang: language,
      title: stripMarks(this.doc.title),
      visible: [...visible],
      missing: [...missing],
      hidden: [...hidden.values()],
      media: [...media],
    };
    const serialized = JSON.stringify(scan);
    if (serialized !== this.lastScan) {
      this.lastScan = serialized;
      this.host.onScan(scan);
    }
  }

  // ── Drawing ──────────────────────────────────────────────────

  /**
   * @description Measures every text (viewport coordinates): the part not clipped by its
   *   ancestors; a text hidden by `visibility` or clipped away entirely has no size.
   */
  private measure(): void {
    const fixedOf = new Map<Element, Element | null>();
    for (const item of this.items) {
      item.covered = false;
      const element = item.element as Element & { checkVisibility?: (options?: object) => boolean };
      if (element.checkVisibility && !element.checkVisibility({ visibilityProperty: true })) {
        item.rect = new DOMRect(0, 0, 0, 0);
        continue;
      }
      // a placeholder is seen only while its field is empty - then the field is its box
      if (item.placeholder && (item.element as HTMLInputElement).value !== '') {
        item.rect = new DOMRect(0, 0, 0, 0);
        continue;
      }
      let { left, top, right, bottom } = (item.range ?? item.element).getBoundingClientRect();
      for (const clipper of item.clippers) {
        const c = clipper.getBoundingClientRect();
        left = Math.max(left, c.left);
        top = Math.max(top, c.top);
        right = Math.min(right, c.right);
        bottom = Math.min(bottom, c.bottom);
      }
      item.rect = right > left && bottom > top ? new DOMRect(left, top, right - left, bottom - top) : new DOMRect(0, 0, 0, 0);
      if (this.isShown(item.rect)) {
        item.covered = this.isCovered(item, fixedOf);
      }
    }
    this.stale = false;
  }

  /** @description Measures the texts when the last measure may be out of date. */
  private ensureMeasured(): void {
    if (this.stale) this.measure();
  }

  /**
   * @description The interval: texts moved by animations are measured and drawn again - not while
   *   the page cannot be seen (another tab, a minimised window).
   */
  private tick(): void {
    if (this.doc.visibilityState === 'hidden') return;
    this.stale = true;
    this.redraw();
  }

  /**
   * @description Whether a fixed layer of the page lies over the middle of a text (an open mobile
   *   menu, a fixed header or bar) - the text is still on the page (scan), only not outlined and
   *   not clickable. Only fixed layers count: an absolutely placed link over a card is part of it.
   * @param item Measured text.
   * @param fixedOf Cache of this pass: element → its fixed ancestor (or itself), null = none.
   * @returns true when covered.
   */
  private isCovered(item: OverlayItem, fixedOf: Map<Element, Element | null>): boolean {
    const r = item.rect!;
    const hit = this.doc.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
    if (!hit || hit === item.element || item.element.contains(hit) || hit.contains(item.element)) {
      return false;
    }
    const layer = this.fixedLayer(hit, fixedOf);
    return !!layer && !layer.contains(item.element);
  }

  /**
   * @param element Element of the page.
   * @param cache Cache of this pass.
   * @returns The element itself or its nearest ancestor placed `position: fixed`, null when none.
   */
  private fixedLayer(element: Element, cache: Map<Element, Element | null>): Element | null {
    if (cache.has(element)) return cache.get(element)!;
    const view = this.doc.defaultView!;
    let layer: Element | null = null;
    for (let node: Element | null = element; node && node !== this.doc.body && node !== this.doc.documentElement; node = node.parentElement) {
      if (view.getComputedStyle(node).position === 'fixed') {
        layer = node;
        break;
      }
    }
    cache.set(element, layer);
    return layer;
  }

  /**
   * @description Shortcuts of the editor pressed in the page go to the admin: Ctrl/Cmd+S saves
   *   (the browser's "save page" is stopped), Esc cancels the selection (an open control of the
   *   page - a menu - still gets its Esc).
   * @param event keydown (capture phase).
   */
  private shortcut(event: KeyboardEvent): void {
    if ((event.ctrlKey || event.metaKey) && !event.altKey && event.key.toLowerCase() === 's') {
      event.preventDefault();
      this.host.onKey('save');
    } else if (event.key === 'Escape' && !event.ctrlKey && !event.metaKey && !event.altKey) {
      this.host.onKey('escape');
    }
  }

  /** @returns Whether a measured box can be seen (has a size). */
  private isShown(rect: DOMRect | null): boolean {
    return !!rect && rect.width > 0.5 && rect.height > 0.5;
  }

  /** @description Redraws on the next frame (scroll / resize bursts). */
  private scheduleRedraw(): void {
    cancelAnimationFrame(this.frame);
    this.frame = requestAnimationFrame(() => this.redraw());
  }

  /** @description Rescans shortly after the page changed. */
  private scheduleScan(): void {
    if (!this.root) return; // stopped meanwhile
    if (this.rescanTimer) clearTimeout(this.rescanTimer);
    this.rescanTimer = setTimeout(() => {
      this.rescanTimer = null;
      this.scan();
    }, RESCAN_DELAY_MS);
  }

  /** @description Draws the outlines of the texts in view and the labels of the hovered / selected ones. */
  private redraw(): void {
    const layer = this.layer;
    if (!layer) return;
    this.ensureMeasured();
    const view = this.doc.defaultView!;
    // what to draw first - the layer is rebuilt only when it differs from what it shows
    const shapes: { box: string; style: string; label?: { className: string; text: string; style: string; below: number; hovered: boolean } }[] = [];
    for (const item of this.items) {
      const r = item.rect;
      if (!this.isShown(r) || item.covered || r!.bottom < -OUTLINE_GAP || r!.top > view.innerHeight + OUTLINE_GAP) continue;
      const selected = item.entry.kind === 'text' ? item.entry.key === this.selectedKey
        : item.entry.kind === 'media' && item.entry.key === this.selectedMedia;
      const hovered = item === this.hovered;
      const missingText = item.entry.missing ? ' m' : '';
      const kindClass = item.entry.kind === 'content' ? ' c' : item.entry.kind === 'media' ? ' g' : '';
      const shape: (typeof shapes)[number] = {
        box: `b${kindClass}${missingText}${hovered ? ' h' : ''}${selected ? ' s' : ''}`,
        style: `left:${r!.left - OUTLINE_GAP}px;top:${r!.top - OUTLINE_GAP}px;width:${r!.width + 2 * OUTLINE_GAP}px;height:${r!.height + 2 * OUTLINE_GAP}px;`,
      };
      if (hovered || selected) {
        const name = item.entry.kind === 'text' ? item.entry.key
          : item.entry.kind === 'media' ? (this.host.mediaLabel?.(item.entry.key) ?? item.entry.key)
          : this.host.contentLabel(item.entry.section);
        // a large medium: the label inside its top edge (above it it may be off the screen)
        const above = item.entry.kind === 'media' ? r!.top + 4 : r!.top - OUTLINE_GAP - 20;
        shape.label = {
          className: `l${kindClass}${missingText}`,
          text: item.entry.missing ? `${this.host.missingLabel()} · ${name}` : name,
          style: `left:${r!.left - OUTLINE_GAP}px;top:${above >= 2 ? above : r!.bottom + OUTLINE_GAP + 2}px;`,
          // the other place of the label (under its text) - used when it would cover another label
          below: r!.bottom + OUTLINE_GAP + 2,
          hovered: hovered && !selected,
        };
      }
      shapes.push(shape);
    }
    const drawing = JSON.stringify([shapes, this.doc.documentElement.clientWidth]);
    if (drawing === this.drawn) return;
    this.drawn = drawing;

    const parts: HTMLElement[] = [];
    for (const shape of shapes) {
      const box = this.doc.createElement('div');
      box.className = shape.box;
      box.style.cssText = shape.style;
      parts.push(box);
      if (shape.label) {
        const label = this.doc.createElement('div');
        label.className = shape.label.className;
        label.textContent = shape.label.text;
        label.style.cssText = shape.label.style;
        label.dataset['below'] = String(shape.label.below);
        label.dataset['hovered'] = shape.label.hovered ? '1' : '';
        parts.push(label);
      }
    }
    layer.replaceChildren(...parts);
    // a label of a text at the right edge would leave the screen - shift it left to fit
    const right = this.doc.documentElement.clientWidth - LABEL_MARGIN;
    const labels = Array.from(layer.querySelectorAll<HTMLElement>('.l'));
    for (const label of labels) {
      const box = label.getBoundingClientRect();
      if (box.right > right) {
        label.style.left = `${Math.max(LABEL_MARGIN, right - box.width)}px`;
      }
    }
    // the label of the hovered text would cover the one of the selected text - put it under its text
    const hoveredLabel = labels.find(label => label.dataset['hovered'] === '1');
    if (hoveredLabel && labels.some(label => label !== hoveredLabel && overlaps(label.getBoundingClientRect(), hoveredLabel.getBoundingClientRect()))) {
      hoveredLabel.style.top = `${hoveredLabel.dataset['below']}px`;
    }
  }

  // ── Pointer ──────────────────────────────────────────────────

  /**
   * @description New text under the pointer: its label and the pointer cursor.
   * @param item Text under the pointer, null = none.
   */
  private hover(item: OverlayItem | null): void {
    if (item === this.hovered) return;
    this.hovered = item;
    this.doc.documentElement.classList.toggle(HOVER_CLASS, !!item);
    this.redraw();
  }

  /**
   * @description A click selects a text (a link around it is not followed, another control - an
   *   accordion of an answer, tabs - works as on the website); a click on content is let
   *   through (opens an answer, a detail) and reported; leaving the editor is blocked.
   * @param event Click (capture phase).
   */
  private click(event: MouseEvent): void {
    // a field of a form is never used: a checkbox does not change, the file picker does not open
    this.blockField(event);
    // a control may show / hide texts by CSS only (an accordion with a checkbox) - scan again
    // once its transition is over
    setTimeout(() => this.scheduleScan(), CLICK_RESCAN_MS);
    const item = event.detail === 0
      ? this.itemOfElement(event.target)
      : this.hit(event.clientX, event.clientY) ?? this.itemOfControl(event.target);
    if (item?.entry.kind === 'text') {
      // A link would leave the page - only the text is selected. Any other control (opening an
      // answer, switching a tab) still works, so a hidden text can be shown and edited.
      if (event.target instanceof Element && event.target.closest('a[href]')) {
        event.preventDefault();
        event.stopImmediatePropagation();
      }
      this.selectedKey = item.entry.key;
      this.selectedMedia = null;
      this.redraw();
      this.host.onSelect(item.entry.key);
      return;
    }
    if (item?.entry.kind === 'content') {
      this.host.onContent(item.entry.section);
    }
    if (item?.entry.kind === 'media') {
      // an image / a video is only selected - a link around it is not followed, a video not played
      event.preventDefault();
      event.stopImmediatePropagation();
      this.selectedMedia = item.entry.key;
      this.selectedKey = null;
      this.redraw();
      this.host.onMedia?.(item.entry.key);
      return;
    }
    this.blockLeaving(event);
  }

  /**
   * @param target Target of an event.
   * @returns Whether it is a field of a form of the page (or a field with an editable placeholder):
   *   in the editor it only shows its texts - nothing is typed, chosen, checked or attached, so no
   *   validation message appears and nothing can be sent.
   */
  private isFormField(target: EventTarget | null): boolean {
    if (!(target instanceof Element) || !target.matches('input, textarea, select, [contenteditable=""], [contenteditable="true"]')) {
      return false;
    }
    return !!target.closest('form') || hasMarks(target.getAttribute('placeholder'));
  }

  /**
   * @description Stops what an event would do in a field of a form (focus, typing, pasting,
   *   dropping, checking, the file picker); the click still selects its text (placeholder).
   * @param event Event in the capture phase.
   */
  private blockField(event: Event): void {
    // files dropped anywhere in a form (a drop zone) are not attached either
    const dropped = (event.type === 'drop' || event.type === 'dragover') && event.target instanceof Element && !!event.target.closest('form');
    if (dropped || this.isFormField(event.target)) {
      event.preventDefault();
      if (dropped) event.stopImmediatePropagation();
    }
  }

  /**
   * @description Text of a focused element (keyboard click).
   * @param target Target of the event.
   * @returns The text in / around it, the smallest first.
   */
  private itemOfElement(target: EventTarget | null): OverlayItem | null {
    if (!(target instanceof Element)) return null;
    const matching = this.items.filter(i => i.element.contains(target) || target.contains(i.element));
    matching.sort((a, b) => (a.element.contains(b.element) ? 1 : b.element.contains(a.element) ? -1 : 0));
    return matching[0] ?? null;
  }

  /**
   * @description Text of a link / button clicked beside its text (its padding, an icon, a number):
   *   the text of the control, a translation before content; another element clicked beside its
   *   text (padding of a paragraph): its text when it holds exactly one.
   * @param target Target of the event.
   * @returns The text, null outside every control with a text.
   */
  private itemOfControl(target: EventTarget | null): OverlayItem | null {
    if (!(target instanceof Element)) return null;
    const control = target.closest('a, button, [role="button"], summary, label');
    if (control) {
      const inside = this.items.filter(i => control.contains(i.element));
      return inside.find(i => i.entry.kind === 'text') ?? inside[0] ?? null;
    }
    // a paragraph / heading clicked in its padding: its one text (never a guess among several)
    const own = this.items.filter(i => target.contains(i.element) && this.isShown(i.rect));
    return own.length === 1 ? own[0] : null;
  }

  /**
   * @description Keeps links from leaving the editor: a new tab / window, another site, e-mail,
   *   phone and downloads are not opened. Links inside the website still work.
   * @param event Click / middle click.
   */
  private blockLeaving(event: MouseEvent): void {
    const link = (event.target instanceof Element) ? event.target.closest('a[href]') as HTMLAnchorElement | null : null;
    if (!link) return;
    const view = this.doc.defaultView!;
    let external = true;
    try {
      const url = new URL(link.href, view.location.href);
      external = url.origin !== view.location.origin;
    } catch {
      external = true;
    }
    if (event.type === 'auxclick' || external || link.target === '_blank' || link.hasAttribute('download')) {
      event.preventDefault();
      event.stopImmediatePropagation();
    }
  }
}

/**
 * @description Whether two boxes overlap.
 * @param a Box.
 * @param b Box.
 * @returns true when they share an area.
 */
function overlaps(a: DOMRect, b: DOMRect): boolean {
  return a.left < b.right && b.left < a.right && a.top < b.bottom && b.top < a.bottom;
}
