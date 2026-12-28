import { Calendar } from '@fullcalendar/core';
import csCalendar from '@fullcalendar/core/locales/cs';
import dayGridPlugin from '@fullcalendar/daygrid';
import flatpickr from 'flatpickr';
import { Czech } from 'flatpickr/dist/l10n/cs.js';
import { bedsText, calendarTitle, countNights, freeBeds, freeBedsInNight, plural, toDay, totalPrice } from './stay';

let pending;

/** The calendar and the form share one request. */
function loadAvailability({ fresh = false } = {}) {
    if (!pending || fresh) {
        pending = fetch('/api/availability', { headers: { Accept: 'application/json' } }).then((response) => {
            if (!response.ok) throw new Error(`Availability request failed (${response.status})`);
            return response.json();
        });
        pending.catch(() => { pending = undefined; });
    }

    return pending;
}

document.addEventListener('DOMContentLoaded', () => {
    const element = document.getElementById('availability-calendar');
    if (!element) return;

    const calendar = new Calendar(element, {
        plugins: [dayGridPlugin],
        initialView: 'dayGridMonth',
        locale: csCalendar,
        firstDay: 1,
        height: 'auto',
        stickyHeaderDates: false,
        dayMaxEvents: 4,
        headerToolbar: { left: 'prev,next', center: 'title', right: 'today' },
        titleFormat: { month: 'short', year: 'numeric' },
        events: (_info, success, failure) => loadAvailability()
            .then(({ bookings }) => success(bookings.map((booking) => ({
                title: calendarTitle(booking),
                start: booking.start_date,
                end: booking.end_date,
                color: booking.reserve_whole ? '#B91C1C' : '#1C64F2',
                display: 'block',
            }))))
            .catch(failure),
        // Long names are cut off in narrow cells
        eventDidMount: ({ el, event }) => { el.title = event.title; },
    });

    calendar.render();
    document.addEventListener('availability-updated', () => calendar.refetchEvents());
});

document.addEventListener('alpine:init', () => {
    window.Alpine.data('bookingManager', () => {
        let picker; // outside of the reactive state, which would wrap it in a proxy

        return {
            loaded: false,
            apiError: false,
            rules: { bed_capacity: 0, prices: {}, deposit_percentage: 0, pending_window: 0 },
            bookings: [],
            start: null,
            end: null,
            guests: { graduate: 0, student: 0, child: 0, external: 0, dog: 0 },
            guestLabelsSingular: { graduate: 'Absolvent', student: 'Student', child: 'Dítě', external: 'Externista', dog: 'Pes' },
            guestLabels: { graduate: 'Absolventů', student: 'Studentů', child: 'Dětí', external: 'Externistů', dog: 'Psů' },
            bedsText,

            // Alpine calls init() by itself.
            async init() {
                await this.load();
                this.initPicker();
                // The server found out that the beds are gone, so show the current state.
                this.$wire.on('availability-changed', () => this.load({ fresh: true }));
            },

            async load(options) {
                try {
                    const { cabin_rules: rules, bookings } = await loadAvailability(options);
                    Object.assign(this, { rules, bookings, loaded: true, apiError: false });
                    picker?.redraw();
                    if (options?.fresh) document.dispatchEvent(new Event('availability-updated'));
                } catch {
                    this.apiError = true;
                }
            },

            initPicker() {
                const maxDate = new Date();
                maxDate.setFullYear(maxDate.getFullYear() + 1);

                picker = flatpickr(this.$refs.datepicker, {
                    mode: 'range',
                    dateFormat: 'j. n. Y',
                    locale: Czech,
                    minDate: 'today',
                    maxDate,
                    // Full days stay clickable, because one can still leave on the day others arrive.
                    onDayCreate: (_dates, _text, _picker, cell) => {
                        const free = freeBedsInNight(this.bookings, this.rules.bed_capacity, toDay(cell.dateObj));
                        if (!this.loaded || free === this.rules.bed_capacity) return;
                        cell.classList.add(free === 0 ? 'day-full' : 'day-partly-free');
                        cell.title = free === 0 ? 'Obsazeno' : `Volno: ${bedsText(free)}`;
                    },
                    onChange: (dates) => {
                        [this.start, this.end] = dates.length === 2 ? dates.map(toDay) : [null, null];
                        // Sent together with the form
                        this.$wire.set('start_date', this.start, false);
                        this.$wire.set('end_date', this.end, false);
                    },
                });
            },

            get nights() {
                return this.start && this.end ? countNights(this.start, this.end) : 0;
            },

            get nightsText() {
                return plural(this.nights, 'noc', 'noci', 'nocí');
            },

            get availableBeds() {
                return this.nights > 0
                    ? freeBeds(this.bookings, this.rules.bed_capacity, this.start, this.end)
                    : this.rules.bed_capacity;
            },

            get totalGuests() {
                const { graduate, student, child, external } = this.guests;

                return graduate + student + child + external;
            },

            get isOverCapacity() {
                return this.totalGuests > this.availableBeds;
            },

            get totalPrice() {
                return totalPrice(this.guests, this.rules.prices, this.nights);
            },

            /** Why the form cannot be sent yet, or an empty string. */
            get missing() {
                if (this.nights === 0) return 'Vyberte den příjezdu a den odjezdu.';
                if (this.availableBeds === 0) return 'V tomto termínu je chata obsazená, vyberte prosím jiný.';
                if (this.totalGuests === 0) return 'Přidejte alespoň jednoho hosta.';
                if (this.isOverCapacity) return `V tomto termínu je volno jen ${bedsText(this.availableBeds)}.`;

                return '';
            },

            setGuests(type, value) {
                const others = this.totalGuests - this.guests[type];
                const most = type === 'dog' ? 20 : Math.max(0, this.availableBeds - others);

                this.guests[type] = Math.min(most, Math.max(0, Number.parseInt(value, 10) || 0));
                this.$wire.set(`${type}_count`, this.guests[type], false);
            },

            formatPrice(value) {
                return new Intl.NumberFormat('cs-CZ', { style: 'currency', currency: 'CZK', maximumFractionDigits: 0 }).format(value ?? 0);
            },
        };
    });
});
