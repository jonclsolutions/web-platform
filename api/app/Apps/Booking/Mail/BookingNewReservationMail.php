<?php
/**
 * @file BookingNewReservationMail.php
 * @path app/Apps/Booking/Mail/BookingNewReservationMail.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description E-mail to an administrator who switched it on (BookingRecipients, off by default):
 *   a visitor made a reservation on the public pages - the event, the day and the time (in the
 *   zone of the installation, with its name), the persons (an event counting persons) and the
 *   name of the visitor; the button opens the reservation in the administration.
 * @note Internal e-mail of the administration (English like the other ones). Never the e-mail,
 *   the phone or the note of the visitor - they stay in the administration (GDPR minimisation).
 *   The footer says how to switch the e-mails off.
 * @dependencies BookingReservation (event loaded), AppTime, CompanyContactInfo,
 *   booking::emails.new-reservation
 */

namespace App\Apps\Booking\Mail;

use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Models\BookingReservation;
use App\Support\Mail\CompanyContactInfo;
use App\Support\Time\AppTime;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class BookingNewReservationMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param BookingReservation $reservation The new reservation.
     */
    public function __construct(public BookingReservation $reservation)
    {
    }

    /** @description Subject with the event and the start. */
    public function envelope(): Envelope
    {
        return new Envelope(subject: 'New reservation: ' . $this->event()->name . ', ' . AppTime::display($this->reservation->starts_at, 'd.m.Y H:i'));
    }

    /** @description The card e-mail with the summary and the link to the administration. */
    public function content(): Content
    {
        $event = $this->event();
        $reservation = $this->reservation;
        $rows = [
            ['label' => 'Event', 'value' => (string) $event->name],
            ['label' => 'When', 'value' => AppTime::display($reservation->starts_at, 'd.m.Y H:i') . '–'
                . AppTime::display($reservation->ends_at, 'H:i T')],
            ['label' => 'Name', 'value' => (string) $reservation->name],
        ];
        if ($event->capacity_unit === BookingEvent::UNIT_PERSONS) {
            $rows[] = ['label' => 'Persons', 'value' => (string) $reservation->persons];
        }

        return new Content(
            view: 'booking::emails.new-reservation',
            with: array_merge(CompanyContactInfo::get(), [
                'rows'     => $rows,
                'adminUrl' => rtrim((string) config('app.frontend_url', ''), '/') . '/admin/booking/reservations?record=' . $reservation->id,
            ]),
        );
    }

    /**
     * @description The event of the reservation.
     * @return BookingEvent
     */
    private function event(): BookingEvent
    {
        return $this->reservation->event;
    }
}
