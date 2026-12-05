<?php
/**
 * @file BookingCancelledMail.php
 * @path app/Apps/Booking/Mail/BookingCancelledMail.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Notice of a cancelled reservation to the visitor: cancelled by the visitor himself
 *   (the confirmation of his cancel link), or by the administration (only when the admin asks for
 *   it - off by default) with the reason when one was written, and the cancellation of the
 *   calendar entry (.ics).
 * @note In the language of the reservation: the cancellation texts of BookingEmailTemplate
 *   (`cancel_*`, edited per language with the confirmation), the texts of the event and the dates.
 * @dependencies BookingReservation, BookingEmailTemplate, BookingMailTexts, IcsCalendar, CompanyContactInfo.
 */

namespace App\Apps\Booking\Mail;

use App\Apps\Booking\Models\BookingReservation;
use App\Apps\Booking\Support\BookingEmailTemplate;
use App\Apps\Booking\Support\BookingLanguage;
use App\Apps\Booking\Support\BookingMailTexts;
use App\Apps\Booking\Support\IcsCalendar;
use App\Support\Mail\CompanyContactInfo;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class BookingCancelledMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @var array<string, string>|null Texts of the e-mail in its language (texts()). */
    private ?array $texts = null;

    /**
     * @param BookingReservation $reservation The cancelled reservation (with its event).
     * @param bool $byAdmin Cancelled by the administration (with its reason) - otherwise by the visitor.
     */
    public function __construct(public BookingReservation $reservation, public bool $byAdmin)
    {
    }

    /**
     * @description Subject with the name of the event.
     * @return Envelope
     */
    public function envelope(): Envelope
    {
        return new Envelope(subject: BookingMailTexts::subject($this->texts()['cancel_subject'], BookingMailTexts::values($this->reservation)));
    }

    /**
     * @description The e-mail: the summary, the reason of the administration, the closing line of
     *   who cancelled it (B12).
     * @return Content
     */
    public function content(): Content
    {
        $texts = $this->texts();
        $values = BookingMailTexts::values($this->reservation);
        $reason = $this->byAdmin ? trim((string) ($this->reservation->cancel_reason ?? '')) : '';
        $by = $this->byAdmin ? 'admin' : 'client';

        return new Content(
            view: 'booking::emails.reservation',
            with: array_merge(CompanyContactInfo::get(), BookingMailTexts::summary($this->reservation->event, $this->reservation, $texts), [
                'emailHtmlLang' => BookingEmailTemplate::htmlLang($this->lang()),
                'heading'       => BookingMailTexts::replace($texts['cancel_title'], $values),
                'greeting'      => BookingMailTexts::replace($texts['greeting'], $values),
                'name'          => (string) $this->reservation->name,
                'intro'         => BookingMailTexts::replace($texts["cancel_intro_{$by}"], $values),
                'eventNote'     => '',
                'cancelUrl'     => null,
                'cancelText'    => '',
                'cancelNote'    => '',
                'reason'        => $reason === '' ? '' : BookingMailTexts::replace($texts['cancel_reason'], ['reason' => $reason]),
                'outro'         => BookingMailTexts::replace($texts["cancel_outro_{$by}"], $values),
            ]),
        );
    }

    /**
     * @description The cancellation of the calendar entry of the confirmation (same UID, METHOD:
     *   CANCEL) - the time goes away from the calendar of the visitor (B13).
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        $host = (string) (parse_url((string) config('app.frontend_url', config('app.url')), PHP_URL_HOST) ?: 'localhost');

        return [
            Attachment::fromData(fn () => IcsCalendar::forReservation($this->reservation->event, $this->reservation, $host, true), 'cancellation.ics')
                ->withMime(IcsCalendar::MIME_CANCEL),
        ];
    }

    /**
     * @description The texts of the e-mail in the language of the reservation, read once per e-mail.
     * @return array<string, string>
     */
    private function texts(): array
    {
        return $this->texts ??= BookingEmailTemplate::forLang($this->lang());
    }

    /** @description Language of the reservation. */
    private function lang(): string
    {
        return $this->reservation->lang ?: BookingLanguage::PRIMARY;
    }
}
