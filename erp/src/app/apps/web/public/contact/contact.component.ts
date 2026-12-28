/**
 * @file contact.component.ts
 * @path src/app/apps/web/public/contact/contact.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Contact / inquiry form of the website (POST raw_request_commissions): subject,
 *   e-mail, phone, message, attachments, the consent with the processing of personal data and the
 *   invisible captcha. Audit of the public part (2026-11):
 *   - the consent is sent (`privacy_consent`) - the server keeps it with its time and the privacy
 *     policy version (VP-13);
 *   - the phone follows the one rule of the server (phoneNumberValidator, VP-07); a field the
 *     server refuses is marked under the field (markServerFieldErrors);
 *   - a failed submit shows its reason above the button (no toast over the navigation) and a
 *     successful one clears it (VP-19).
 *   Layout (design A, 2026-12): the form sits in one card - topic as chips (radio buttons), labels
 *   inside the field boxes, attachments behind a link. Beside it a list of what helps us to know,
 *   under it the free consultation (its button prepares the message). `?type=` chooses the topic.
 * @dependencies CaptchaComponent, MultiFileUploadComponent, UploadRulesService, public-form-errors,
 *   phone-number
 */
import { Component, ChangeDetectionStrategy, ViewChild, signal, inject, ElementRef, Injector, afterNextRender } from '@angular/core';
import { DOCUMENT } from '@angular/common';
import { ActivatedRoute, RouterModule } from '@angular/router';
import { ReactiveFormsModule, FormBuilder, FormGroup, Validators } from '@angular/forms';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { MultiFileUploadComponent } from '../../../../shared/components/multi-file-upload/multi-file-upload.component';
import { CaptchaComponent } from '../../../../shared/components/captcha/captcha.component';
import { UploadRulesService } from '../../../../shared/services/upload-rules.service';
import { UploadRule, isAttachmentRejection } from '../../../../shared/utils/upload-rules';
import { markServerFieldErrors, publicFormErrorKey } from '../../../../shared/utils/public-form-errors';
import { PHONE_MAX_LENGTH, phoneNumberValidator } from '../../../../shared/utils/phone-number';
import { switchMap } from 'rxjs';
import * as Web from '../web-providers';
import { RevealDirective } from '../motion/reveal.directive';
import { RevealTextDirective } from '../motion/reveal-text.directive';
import { ContactNetworkComponent, NetworkItem } from './contact-network/contact-network.component';
import { WebIconComponent } from '../components/web-icon/web-icon.component';
import { companyDisplayName } from '../../../../shared/utils/company-name';

@Component({
selector: 'app-contact',
standalone: true,
imports: [RouterModule, ReactiveFormsModule, MultiFileUploadComponent, CaptchaComponent, RevealDirective, RevealTextDirective, ContactNetworkComponent, WebIconComponent],
templateUrl: './contact.component.html',
styleUrls: ['../shared-styles/form-fields.css', './contact.component.css', './contact-network-frame.css'],
changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ContactComponent extends BasePublicComponent {

  /** Attachment rules of the API (allowed types, limits) - null until loaded / when unavailable. */
  attachmentRules: UploadRule | null = null;
  private uploadRules = inject(UploadRulesService);
  private readonly route = inject(ActivatedRoute, { optional: true });
  private readonly document = inject(DOCUMENT);
protected readonly translationKey = 'contact';
protected override readonly loadSiteSettings = true;

contactForm!: FormGroup;
isSubmitted = signal(false);
private readonly injector = inject(Injector);
/** The thank-you that takes the place of the form. */
@ViewChild('successPanel') private successPanel?: ElementRef<HTMLElement>;
isLoading   = signal(false);
/** Reason of the last refused submit, shown above the button (null = none). */
submitError = signal<string | null>(null);
/** Last built ways to reach us and the key they were built from (same array while nothing changes). */
private network: { key: string; items: NetworkItem[] } | null = null;
/** Longest phone number (the rule of the server). */
readonly phoneMaxLength = PHONE_MAX_LENGTH;
selectedFiles: File[] = [];
/** Topics of the enquiry, in the order of the chips (values of the API field `thema`). */
readonly topics = ['new_project', 'support', 'careers', 'other'] as const;
/** The attachment uploader is shown (opened by the "Add attachment" link; stays open). */
attachmentsOpen = false;
stats: { value: string; label: string }[] = [];
/** What helps us to know - the list beside the form (texts `contact.brief.items`). */
briefItems: string[] = [];

/** Invisible bot protection (Turnstile + honeypot) - supplies the token on submit. */
@ViewChild(CaptchaComponent) captcha!: CaptchaComponent;

/** Current language of the public page when the form was loaded. */
currentLang = 'cz';


constructor(private fb: FormBuilder) {
super();
  }

// Hook called after the initialization in the base class
protected override onInit(): void {
    this.uploadRules.rules('raw_request_commission')
      .pipe(Web.takeUntil(this.destroy$))
      .subscribe(rules => { this.attachmentRules = rules; this.cdr.markForCheck(); });
this.initForm();
this.currentLanguage$
      .pipe(Web.takeUntil(this.destroy$))
      .subscribe(lang => { this.currentLang = lang; });
  }

// Hook called after the translations are loaded
protected override onTranslationsLoaded(translations: any): void {
const brief = this.t?.brief?.items;
this.briefItems = Array.isArray(brief) ? brief.filter(item => typeof item === 'string' && item.trim()) : [];
// Extract the 'home' data for the statistics
const h = translations.home;
if (h) {
this.stats = [
        { value: h.stats_projects_count, label: h.stats_projects_text },
        { value: h.stats_years_count, label: h.stats_years_text },
        { value: h.stats_solutions_count, label: h.stats_solutions_text },
      ];
    }
  }
  /**
   * @description Builds the form. The subject is preselected to 'new_project' (the most common
   * reason of a contact) - the visitor can change it, an empty choice stays invalid.
   */
  private initForm(): void {
this.contactForm = this.fb.group({
subject: [this.topicFromAddress(), Validators.required],
email: ['', [Validators.required, Validators.email]],
phone: ['', [phoneNumberValidator, Validators.maxLength(PHONE_MAX_LENGTH)]],
message: ['', [Validators.required, Validators.minLength(10), Validators.maxLength(10000)]],
gdpr: [false, Validators.requiredTrue],
    });
  }

  /**
   * @description Topic of the address (`/contact?type=careers`): the links of the other pages choose
   *   it. Anything that is not a topic of the form is a new project.
   * @returns One of `topics`.
   */
  private topicFromAddress(): string {
    const type = this.route?.snapshot?.queryParamMap?.get('type') ?? '';
    return (this.topics as readonly string[]).includes(type) ? type : 'new_project';
  }

  /**
   * @description "Arrange a consultation": a new project with a prepared message (a message the
   *   visitor already wrote stays) and the cursor at its end, so only the time has to be added.
   */
  arrangeCall(): void {
    const message = this.contactForm.get('message');
    this.contactForm.patchValue({ subject: 'new_project' });
    if (!message?.value?.trim()) message?.setValue(this.t?.call?.message ?? '');
    const field = this.document.getElementById('message') as HTMLTextAreaElement | null;
    field?.focus();
    field?.setSelectionRange(field.value.length, field.value.length);
    this.cdr.markForCheck();
  }

get btnText(): string {
if (!this.t) return '...';
return this.isLoading() ? this.t.buttons.sending : this.t.buttons.send;
  }
  get attachmentUploaderTexts() {
    const s = this.t?.attachment_uploader;
    if (!s) return {};
    return {
      limitsHint: s.limits_hint,
      existingSectionTitle: s.existing_section_title,
      removeExistingTitle: s.remove_existing_title,
      dropzoneLabel: s.dropzone_label,
      errorMaxFilesWithExisting: s.error_max_files_with_existing,
      errorMaxFiles: s.error_max_files,
      errorFileTooLarge: s.error_file_too_large,
      errorTotalSizeExceeded: s.error_total_size_exceeded,
      totalLabel: s.total_label,
      totalNewSuffix: s.total_new_suffix,
      errorFileType: s.error_file_type,
      allowedTypesHint: s.allowed_types_hint,
    };
  }

/**
   * @description Takes the current file list from MultiFileUploadComponent. The component guards
   * the client-side limit (10 files / 20 MB / 50 MB total) itself - only a UX aid, the real limit
   * is always enforced by the backend (StoreWebRawRequestCommissionRequest).
   */
onFilesChanged(files: File[]): void {
this.selectedFiles = files;
  }

/**
   * @description Sends the inquiry: waits for the token of the background captcha check (usually
   * ready already), then posts the multipart form with the token and the honeypot value.
   */
onSubmit(): void {
if (this.contactForm.invalid || this.isLoading()) return;

this.isLoading.set(true);
this.submitError.set(null);
this.cdr.markForCheck();

const formData = new FormData();
const formValues = this.contactForm.value;

formData.append('thema', formValues.subject);
formData.append('contact_email', formValues.email);
if (formValues.phone?.trim()) {
formData.append('contact_phone', formValues.phone);
    }
formData.append('order_description', formValues.message);
formData.append('lang', this.currentLang);
// The consent of the checkbox - the server requires it and keeps its proof (VP-13).
formData.append('privacy_consent', formValues.gdpr ? '1' : '0');

this.selectedFiles.forEach(file => {
formData.append('attachments[]', file, file.name);
    });

this.captcha.nextToken()
      .pipe(
switchMap(token => {
this.captcha.appendTo(formData, token);
return this.publicDataService.post('raw_request_commissions', formData);
        }),
Web.finalize(() => {
this.isLoading.set(false);
this.cdr.markForCheck();
        }),
Web.takeUntil(this.destroy$),
      )
      .subscribe({
next: () => {
this.submitError.set(null);
this.isSubmitted.set(true);
this.cdr.markForCheck();
// the page has become shorter by the whole form - keep the thank-you on the screen
afterNextRender(() => this.successPanel?.nativeElement.scrollIntoView({ block: 'center' }), { injector: this.injector });
        },
error: (err) => {
// The token is single-use - the server consumed it, the next attempt needs a new one.
this.captcha.reset();
// Translated text by status, never the (English) API message (findings #45 / #53); a refused
// field is marked under the field itself (VP-07).
const kind = publicFormErrorKey(err);
const fields = kind ? 0 : markServerFieldErrors(err, this.contactForm, ContactComponent.SERVER_FIELDS);
const msg = kind === 'captcha' ? (this.t?.errors?.captcha_failed ?? this.t?.errors?.submit_error)
  : kind === 'email_limit' ? (this.t?.errors?.email_limit ?? this.t?.errors?.too_many_requests)
  : err?.status === 429 ? this.t?.errors?.too_many_requests
  : isAttachmentRejection(err) ? (this.t?.errors?.attachment_rejected ?? this.t?.errors?.submit_error)
  : fields > 0 ? (this.t?.errors?.check_fields ?? this.t?.errors?.submit_error)
  : this.t?.errors?.submit_error;
this.submitError.set(msg ?? null);
this.cdr.markForCheck();
        },
      });
  }

/** @description API fields of the form → its controls (markServerFieldErrors). */
private static readonly SERVER_FIELDS: Record<string, string> = {
  thema: 'subject', contact_email: 'email', contact_phone: 'phone', order_description: 'message', privacy_consent: 'gdpr',
};

/**
 * @description Name in the company chip of the contact network: the name customers know, else
 *   the registered name (company-name.ts); '' before the settings load (the page then shows
 *   its own text).
 * @returns The name.
 */
companyName(): string {
return companyDisplayName(this.settings);
}

/**
 * @description The ways to reach us for the contact network: e-mail and phone from the site
 *   settings (missing ones left out), then the form. The address is not shown here (it stays in
 *   the footer). Rebuilt only when one of them changes.
 * @returns The items, from top to bottom.
 */
networkItems(): NetworkItem[] {
const s = this.settings ?? {};
const form = this.t?.network?.form ?? '';
const key = [s.contact_email, s.contact_phone, form].join('|');
if (this.network?.key === key) return this.network.items;
const items: NetworkItem[] = [];
if (s.contact_email) items.push({ key: 'email', icon: 'mail', label: s.contact_email, href: `mailto:${s.contact_email}` });
if (s.contact_phone) items.push({ key: 'phone', icon: 'phone', label: s.contact_phone, href: this.phoneHref });
items.push({ key: 'form', icon: 'chat', label: form });
this.network = { key, items };
return items;
  }

fieldInvalid(name: string): boolean {
const ctrl = this.contactForm.get(name);
return !!(ctrl && ctrl.invalid && (ctrl.dirty || ctrl.touched));
  }

}
