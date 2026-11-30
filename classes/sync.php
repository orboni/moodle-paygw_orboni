<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace paygw_orboni;

use core_payment\helper as payment_helper;

/**
 * An Orboni checkout session, read back, onto its purchase. The one place a
 * purchase changes for a payment: the webhook, the buyer's return and the
 * scheduled task all come here, and the session is read under the purchase's
 * lock, so the purchase follows the payment whatever arrives first, twice or
 * out of order, and nothing older is applied over something newer.
 *
 * A webhook's event counts as taken only once everything it asks is done:
 * when something fails, Orboni sends it again, and the scheduled task reads
 * the purchase back too.
 *
 * - complete + paid → Moodle's payment record and the item delivered (for a
 *   course: the enrolment), each once; what fails is tried again;
 * - on its way (processing), short of the amount (partially_paid) or held for
 *   the site's review (held) → a line in the purchase's history;
 * - expired with nothing paid → the purchase closed, if it is still its
 *   current session;
 * - money that paid it left the chain (payment_reversed) → the site's
 *   administrators told: Moodle has no way to take a delivered item back.
 *
 * @package    paygw_orboni
 * @copyright  2026 Orboni <support@orboni.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sync {
    /** @var string The event of money that paid a session leaving the chain */
    public const REVERSED = 'checkout.session.payment_reversed';

    /** @var string The event of more money after a session was paid */
    public const EXTRA = 'checkout.session.extra_received';

    /** @var string[] Orboni's network keys as people write them; a network added later reads as its key */
    public const CHAIN_NAMES = [
        'tron' => 'TRON', 'ethereum' => 'Ethereum', 'bsc' => 'BNB Chain', 'solana' => 'Solana', 'ton' => 'TON',
        'polygon' => 'Polygon', 'base' => 'Base', 'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism',
        'avalanche' => 'Avalanche', 'bitcoin' => 'Bitcoin', 'litecoin' => 'Litecoin', 'dogecoin' => 'Dogecoin',
        'bitcoincash' => 'Bitcoin Cash', 'xrp' => 'XRP Ledger', 'stellar' => 'Stellar',
    ];

    /**
     * Reads a session back and applies it, under the purchase's lock: the
     * webhook and the buyer's return can land in the same second.
     *
     * @param int $id The purchase
     * @param api $api Orboni, with the payment account's key
     * @param string $sessionid The session a webhook is about; without one, the session that paid, or else the current one
     * @param string $event The webhook's type, when a webhook brought it
     * @param string $eventid The webhook's id
     * @return bool|null true applied, false an event already taken (or nothing to read), null the purchase is busy
     * @throws \Throwable The session could not be read, or not everything could be done: try again later
     */
    public function read_locked(int $id, api $api, string $sessionid = '', string $event = '', string $eventid = ''): ?bool {
        $factory = \core\lock\lock_config::get_lock_factory('paygw_orboni');
        $lock = $factory->get_lock('purchase_' . $id, 5);
        if (!$lock) {
            return null;
        }

        try {
            $row = purchases::get($id);
            if ($row === null || ($eventid !== '' && in_array($eventid, $row->events, true))) {
                return false;
            }
            if ($sessionid === '') {
                $sessionid = $row->paidsession !== '' ? $row->paidsession : $row->sessionid;
            }
            if ($sessionid === '') {
                return false;
            }
            $session = $api->get_session($sessionid);

            // Read again: the button may have been pressed meanwhile (a newer session).
            $row = purchases::get($id);
            if ($row === null) {
                return false;
            }
            $this->apply($row, $session, $event);

            if ($eventid !== '') {
                $row->events[] = $eventid;
                purchases::save($id, ['events' => array_slice($row->events, -purchases::EVENTS_KEPT)]);
            }

            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * This purchase's session: made for it by this site. The webhook checks
     * the same before reading anything back, and a session read back is
     * checked again here.
     *
     * @param \stdClass $row The purchase
     * @param array $session The checkout session
     * @return bool
     */
    public static function belongs(\stdClass $row, array $session): bool {
        $id = (string) ($session['id'] ?? '');
        $metadata = is_array($session['metadata'] ?? null) ? $session['metadata'] : [];

        return $id !== ''
            && in_array($id, $row->sessions, true)
            && (string) ($session['client_reference_id'] ?? '') === (string) $row->id
            && (string) ($metadata['moodle_site'] ?? '') === checkout::site_key();
    }

    /**
     * The session onto the purchase.
     *
     * @param \stdClass $row The purchase
     * @param array $session The checkout session
     * @param string $event The webhook's type
     */
    private function apply(\stdClass $row, array $session, string $event): void {
        $id = (int) $row->id;
        $sessionid = (string) ($session['id'] ?? '');
        if (!self::belongs($row, $session)) {
            checkout::log(sprintf('Purchase %d: session %s is not this purchase\'s; left alone.', $id, $sessionid));

            return;
        }

        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');
        $seen = $sessionid . ':' . $status . ':' . $payment;
        $paidhere = $status === 'complete' && $payment === 'paid';

        if ($row->paidsession !== '') {
            if ($row->paidsession === $sessionid && $paidhere && (int) $row->delivered !== purchases::DELIVERED) {
                // Taken before, but not delivered yet: it goes on from there.
                $this->deliver($row, $session);
            }
            $this->after_paid($row, $session, $event, $paidhere, $seen);

            return;
        }

        if ($row->seen === $seen) {
            return;
        }
        if ($paidhere) {
            $this->complete($row, $session, $seen);

            return;
        }
        $this->unpaid($row, $session, $status, $payment);
        purchases::save($id, ['seen' => $seen]);
    }

    /**
     * A session of a purchase nothing has paid yet, itself not paid in full.
     *
     * @param \stdClass $row The purchase
     * @param array $session The checkout session
     * @param string $status Its status
     * @param string $payment Its payment status
     */
    private function unpaid(\stdClass $row, array $session, string $status, string $payment): void {
        $id = (int) $row->id;
        switch ($payment) {
            case 'processing':
                purchases::note($id, 'noteprocessing');

                return;

            case 'partially_paid':
                purchases::note($id, $status === 'expired' ? 'notepartlyclosed' : 'notepartly', (object) [
                    'received' => currencies::money($session, 'amount_received'),
                    'due' => currencies::money($session, 'amount_due'),
                ]);
                if ($status === 'expired') {
                    $this->tell($row, 'attentionpartly', (object) [
                        'received' => currencies::money($session, 'amount_received'),
                        'due' => currencies::money($session, 'amount_due'),
                    ]);
                }

                return;

            case 'held':
                $reason = (string) ($session['review_reason'] ?? '—');
                purchases::note($id, 'noteheld', $reason);
                $this->tell($row, 'attentionheld', $reason);

                return;
        }

        // A newer session (the buyer pressed the button again) still counts.
        if (
            $status === 'expired' && $payment === 'unpaid'
                && $row->sessionid === (string) $session['id'] && $row->status === 'pending'
        ) {
            purchases::save($id, ['status' => 'expired']);
            purchases::note($id, 'noteexpired');
        }
    }

    /**
     * Paid in full: taken, then delivered. It is taken first, so that nothing
     * asks the buyer to pay again while the delivery is tried.
     *
     * @param \stdClass $row The purchase
     * @param array $session The checkout session
     * @param string $seen session:status:payment_status
     */
    private function complete(\stdClass $row, array $session, string $seen): void {
        $id = (int) $row->id;
        $asked = (int) ($session['amount_total'] ?? 0);
        $askedin = strtoupper((string) ($session['currency'] ?? ''));
        try {
            $due = checkout::due($row->component, $row->paymentarea, (int) $row->itemid);
            $payable = payment_helper::get_payable($row->component, $row->paymentarea, (int) $row->itemid);
            $currency = strtoupper($payable->get_currency());
        } catch (\Throwable $e) {
            // The item is gone (a deleted course or enrolment method): nothing left to deliver.
            $due = $asked;
            $currency = $askedin;
        }

        // The price was raised (or its currency changed) after the buyer was sent to pay.
        if ($askedin !== $currency || $asked < $due) {
            $a = (object) ['paid' => currencies::format($asked, $askedin), 'due' => currencies::format($due, $currency)];
            purchases::note($id, 'notepricechanged', $a);
            $this->tell($row, 'attentionpricechanged', $a);
            purchases::save($id, ['seen' => $seen]);

            return;
        }

        // Paid again after its payment was reversed: it was delivered the first time.
        $delivered = (int) $row->delivered === purchases::DELIVERED;
        purchases::save($id, [
            'paidsession' => (string) $session['id'],
            'paidat' => time(),
            'seen' => $seen,
            'status' => $delivered ? 'paid' : 'pending',
        ]);
        purchases::note($id, 'notepaid', $this->paid_line($session));
        if (!$delivered) {
            $this->deliver($row, $session);
        }
    }

    /**
     * A purchase taken as paid: Moodle's payment record, made once, then the
     * item delivered. What fails is tried again by the webhook, the buyer's
     * return and the scheduled task; the administrators are told once.
     *
     * @param \stdClass $row The purchase
     * @param array $session The checkout session that paid it
     * @throws \Throwable It could not be delivered
     */
    private function deliver(\stdClass $row, array $session): void {
        global $DB;

        $id = (int) $row->id;
        $currency = strtoupper((string) $session['currency']);
        try {
            $paymentid = (int) $row->paymentid;
            if ($paymentid === 0) {
                // The record and its id on the purchase together: a second try never makes another.
                $transaction = $DB->start_delegated_transaction();
                $paymentid = (int) payment_helper::save_payment(
                    (int) $row->accountid,
                    $row->component,
                    $row->paymentarea,
                    (int) $row->itemid,
                    (int) $row->userid,
                    currencies::major((int) $session['amount_total'], $currency),
                    $currency,
                    'orboni'
                );
                purchases::save($id, ['paymentid' => $paymentid]);
                $transaction->allow_commit();
            }
            if (
                !payment_helper::deliver_order(
                    $row->component,
                    $row->paymentarea,
                    (int) $row->itemid,
                    $paymentid,
                    (int) $row->userid
                )
            ) {
                throw new \moodle_exception('errornotdelivered', 'paygw_orboni');
            }
        } catch (\Throwable $e) {
            // Whatever was left open goes first, or what is written below would go with it.
            if ($DB->is_transaction_started()) {
                $DB->force_transaction_rollback();
            }
            checkout::log(sprintf('Purchase %d: paid, but could not be delivered: %s', $id, $e->getMessage()));
            if ((int) $row->delivered !== purchases::FAILED) {
                purchases::note($id, 'notenotdelivered', $e->getMessage());
                $this->tell($row, 'attentionnotdelivered', $e->getMessage());
                purchases::save($id, ['delivered' => purchases::FAILED]);
            }

            throw $e;
        }

        purchases::save($id, ['status' => 'paid', 'delivered' => purchases::DELIVERED]);
        purchases::note($id, 'notedelivered');
    }

    /**
     * A session of a purchase already paid.
     *
     * @param \stdClass $row The purchase
     * @param array $session The checkout session
     * @param string $event The webhook's type
     * @param bool $paidhere Whether this session is paid in full
     * @param string $seen session:status:payment_status
     */
    private function after_paid(\stdClass $row, array $session, string $event, bool $paidhere, string $seen): void {
        $id = (int) $row->id;
        $sessionid = (string) $session['id'];

        if ($row->paidsession === $sessionid) {
            // Its webhook may have been lost: the session says it too.
            $reversed = $event === self::REVERSED || (string) ($session['review_reason'] ?? '') === 'reversed';
            if ($reversed && !$paidhere) {
                checkout::log(sprintf('Purchase %d: payment reversed on session %s.', $id, $sessionid));
                $received = currencies::money($session, 'amount_received');
                purchases::note($id, 'notereversed', $received);
                $this->tell($row, 'attentionreversed', $received);
                // Not paid any more: this session, read back as the current one, marks it paid again.
                purchases::save($id, [
                    'paidsession' => '',
                    'paidat' => 0,
                    'sessionid' => $sessionid,
                    'seen' => $seen,
                    'status' => 'pending',
                ]);
            } else if ($event === self::EXTRA) {
                purchases::note($id, 'noteextra', currencies::money($session, 'amount_received'));
            }

            return;
        }

        // Another of the purchase's sessions paid too: the buyer paid twice.
        if ($paidhere && $row->seen !== $seen) {
            $a = (object) ['session' => $sessionid, 'amount' => currencies::money($session, 'amount_received')];
            purchases::note($id, 'notepaidtwice', $a);
            $this->tell($row, 'attentionpaidtwice', $a);
            purchases::save($id, ['seen' => $seen]);
        }
    }

    /**
     * "479.65 DOGE on Dogecoin (24.00 EUR), session cs_test_…".
     *
     * @param array $session The checkout session
     * @return string
     */
    private function paid_line(array $session): string {
        $payment = is_array($session['payment'] ?? null) ? $session['payment'] : [];
        $line = currencies::money($session, 'amount_received');
        if (isset($payment['coin'], $payment['amount'])) {
            $chain = (string) ($payment['chain'] ?? '');
            $line = $payment['amount'] . ' ' . $payment['coin'] . ' ' . get_string('on', 'paygw_orboni') . ' '
                . (self::CHAIN_NAMES[$chain] ?? ucfirst($chain)) . ' (' . $line . ')';
        }
        $line .= ', ' . $session['id'];
        if (empty($session['livemode'])) {
            $line .= ' ' . get_string('notetest', 'paygw_orboni');
        }
        if (!empty($session['paid_late'])) {
            $line .= ' ' . get_string('notelate', 'paygw_orboni');
        }

        return $line;
    }

    /**
     * Tells the site's administrators about a purchase that needs a person:
     * a Moodle notification (email and the bell, by their preferences).
     *
     * @param \stdClass $row The purchase
     * @param string $identifier The string of what happened
     * @param mixed $a Its arguments
     */
    private function tell(\stdClass $row, string $identifier, $a = null): void {
        $buyer = \core_user::get_user((int) $row->userid);
        $what = (object) [
            'id' => $row->id,
            'item' => $row->description !== '' ? $row->description : $row->component,
            'buyer' => $buyer ? fullname($buyer) : '#' . $row->userid,
        ];
        $url = new \moodle_url('/payment/gateway/orboni/purchases.php', ['id' => $row->id]);

        foreach (get_admins() as $admin) {
            $message = new \core\message\message();
            $message->component = 'paygw_orboni';
            $message->name = 'attention';
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $admin;
            $message->subject = get_string('attentionsubject', 'paygw_orboni', $what);
            $text = get_string($identifier, 'paygw_orboni', $a) . "\n\n" . get_string('attentionfooter', 'paygw_orboni', $what);
            $message->fullmessage = $text . "\n" . $url->out(false);
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = '';
            $message->smallmessage = $message->subject;
            $message->notification = 1;
            $message->contexturl = $url->out(false);
            $message->contexturlname = get_string('purchases', 'paygw_orboni');
            try {
                message_send($message);
            } catch (\Throwable $e) {
                checkout::log(sprintf('Purchase %d: could not notify an administrator: %s', $row->id, $e->getMessage()));
            }
        }
    }
}
