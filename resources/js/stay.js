// Date, capacity and price rules of the booking form. The server checks everything again.
// Days are "YYYY-MM-DD" strings, so neither time zones nor daylight saving can shift them.

/** Local calendar day of a Date object. */
export function toDay(date) {
    const pad = (number) => String(number).padStart(2, '0');

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

export function addDays(day, count) {
    const date = new Date(`${day}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() + count);

    return date.toISOString().slice(0, 10);
}

export function countNights(start, end) {
    return Math.round((Date.parse(`${end}T00:00:00Z`) - Date.parse(`${start}T00:00:00Z`)) / 86_400_000);
}

/** Free beds in one night. The day of departure is free again. */
export function freeBedsInNight(bookings, capacity, night) {
    let reserved = 0;

    for (const booking of bookings) {
        if (night >= booking.start_date && night < booking.end_date) {
            if (booking.reserve_whole) return 0;
            reserved += booking.reserved_beds;
        }
    }

    return Math.max(0, capacity - reserved);
}

/** Free beds for a whole stay, which is as many as in its fullest night. */
export function freeBeds(bookings, capacity, start, end) {
    let free = capacity;

    for (let night = start; night < end; night = addDays(night, 1)) {
        free = Math.min(free, freeBedsInNight(bookings, capacity, night));
    }

    return free;
}

export function totalPrice(guests, prices, nights) {
    const perNight = Object.entries(guests).reduce((sum, [type, count]) => sum + count * (prices[type] ?? 0), prices.wood ?? 0);

    return perNight * nights;
}

/** plural(3, 'noc', 'noci', 'nocí') → "3 noci" */
export function plural(count, one, few, many) {
    return `${count} ${count === 1 ? one : count >= 2 && count <= 4 ? few : many}`;
}

export function bedsText(count) {
    return plural(count, 'lůžko', 'lůžka', 'lůžek');
}

/** Why the booking form cannot be sent yet, or an empty string. */
export function missingStep({ unavailable, nights, availableBeds, guests }) {
    if (unavailable) return 'Obsazenost chaty se nepodařilo načíst. Obnovte prosím stránku.';
    if (nights === 0) return 'Vyberte den příjezdu a den odjezdu.';
    if (availableBeds === 0) return 'V tomto termínu je chata obsazená, vyberte prosím jiný.';
    if (guests === 0) return 'Přidejte alespoň jednoho hosta.';
    if (guests > availableBeds) return `V tomto termínu je volno jen ${bedsText(availableBeds)}.`;

    return '';
}

export function calendarTitle(booking) {
    const beds = booking.reserve_whole ? 'celá chata' : bedsText(booking.reserved_beds);
    const status = booking.status === 'deposit_paid' ? 'potvrzeno' : 'rezervace';

    return `${booking.customer_name ?? 'Obsazeno'} (${beds}; ${status})`;
}
