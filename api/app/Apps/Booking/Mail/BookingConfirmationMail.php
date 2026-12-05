<?php
/**
 * @file BookingConfirmationMail.php
 * @path app/Apps/Booking/Mail/BookingConfirmationMail.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Confirmation of a reservation to the visitor: the event, the day and the time
 *   (in the zone of the installation), the place, the persons, the text of the event for the
 *   confirmation, the cancel link (when the visitor may cancel) with its deadline, and the
 *   calendar file (.ics). Sent after a reservation of the public form, and after one made by the
 *   administration when the admin asks for it.
 * @note In the language of the reservation (`lang` - the page the visitor booked on, or the one
 *   the administration chose): the texts of BookingEmailTemplate (edited per language), the texts
 *   of the event, the dates and the calendar file; a missing text uses the Czech one.
 * @dependencies BookingEvent, BookingReservation, BookingEmailTemplate, BookingMailTexts,
 *   IcsCalendar, CompanyContactInfo.
 */

namespace App\Apps\Booking\Mail;

use App\Apps\Booking\Models\BookingEvent;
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

class BookingConfirmationMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @var array<string, string>|null Texts of the e-mail in its language (texts()). */
    private ?array $texts = null;

    /**
     * @param BookingReservation $reservation The reservation (its event is loaded).
     * @param string|null $cancelUrl The cancel link (null = the visitor may not cancel).
     */
    public function __construct(public BookingReservation $reservation, public ?string $cancelUrl)
    {
    }

    /** @description Subject with the name of the event. */
    public function envelope(): Envelope
    {
        return new Envelope(subject: BookingMailTexts::subject($this->texts()['subject'], BookingMailTexts::values($this->reservation)));
    }

    /** @description The card e-mail of the reservations. */
    public function content(): Content
    {
        $texts = $this->texts();
        $values = BookingMailTexts::values($this->reservation);

        return new Content(
            view: 'booking::emails.reservation',
            with: array_merge(CompanyContactInfo::get(), BookingMailTexts::summary($this->event(), $this->reservation, $texts), [
                'emailHtmlLang' => BookingEmailTemplate::htmlLang($this->lang()),
                'heading'       => BookingMailTexts::replace($texts['title'], $values),
                'greeting'      => BookingMailTexts::replace($texts['greeting'], $values),
                'name'          => (string) $this->reservation->name,
                'intro'         => BookingMailTexts::replace($texts['intro'], $values),
                'eventNote'     => (string) ($this->event()->text('confirmation_note', $this->lang()) ?? ''),
                'cancelUrl'     => $this->cancelUrl,
                'cancelText'    => $texts['cancel_button'],
                'cancelNote'    => $this->cancelUrl === null ? '' : BookingMailTexts::cancelDeadline($this->event(), $this->reservation, $texts),
                'reason'        => '',
                'outro'         => BookingMailTexts::replace($texts['outro'], $values),
            ]),
        );
    }

    /**
     * @description The calendar file of the reservation (texts of the event in its language).
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        $host = (string) (parse_url((string) config('app.frontend_url', config('app.url')), PHP_URL_HOST) ?: 'localhost');

        return [
            Attachment::fromData(fn () => IcsCalendar::forReservation($this->event(), $this->reservation, $host), 'reservation.ics')
                ->withMime(IcsCalendar::MIME),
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

    /** @description The event of the reservation. */
    private function event(): BookingEvent
    {
        return $this->reservation->event;
    }
}
