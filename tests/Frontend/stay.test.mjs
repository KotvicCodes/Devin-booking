import assert from 'node:assert/strict';
import test from 'node:test';
import { addDays, bedsText, calendarTitle, countNights, freeBeds, freeBedsInNight, missingStep, toDay, totalPrice } from '../../resources/js/stay.js';

process.env.TZ = 'Europe/Prague';

const booking = (start_date, end_date, reserved_beds, reserve_whole = false) => ({ start_date, end_date, reserved_beds, reserve_whole });

test('nights are counted correctly across both daylight saving changes', () => {
    assert.equal(countNights('2027-03-27', '2027-03-29'), 2);
    assert.equal(countNights('2027-10-30', '2027-11-01'), 2); // 49 hours used to count as 3 nights
    assert.equal(addDays('2027-10-30', 2), '2027-11-01');
    assert.equal(addDays('2027-12-31', 1), '2028-01-01');
});

test('a picked date keeps its local calendar day', () => {
    assert.equal(toDay(new Date(2027, 0, 5)), '2027-01-05');
    assert.equal(toDay(new Date(2027, 9, 31, 23, 59)), '2027-10-31');
});

test('free beds follow the fullest night of the stay', () => {
    const bookings = [booking('2027-05-01', '2027-05-04', 10), booking('2027-05-03', '2027-05-05', 15)];

    assert.equal(freeBeds(bookings, 30, '2027-05-01', '2027-05-03'), 20);
    assert.equal(freeBeds(bookings, 30, '2027-05-02', '2027-05-05'), 5);
    assert.equal(freeBeds(bookings, 30, '2027-05-05', '2027-05-08'), 30);
    assert.equal(freeBeds(bookings, 20, '2027-05-03', '2027-05-04'), 0);
});

test('a whole-cabin booking blocks its nights but not the day of departure', () => {
    const bookings = [booking('2027-05-01', '2027-05-03', 2, true)];

    assert.equal(freeBedsInNight(bookings, 30, '2027-05-02'), 0);
    assert.equal(freeBedsInNight(bookings, 30, '2027-05-03'), 30);
    assert.equal(freeBeds(bookings, 30, '2027-04-29', '2027-05-01'), 30);
});

test('the price estimate matches the server formula', () => {
    const prices = { graduate: 100, student: 120, child: 50, external: 200, dog: 50, wood: 3000 };

    assert.equal(totalPrice({ graduate: 2, student: 0, child: 0, external: 0, dog: 1 }, prices, 2), 6500);
    assert.equal(totalPrice({ graduate: 2, dog: 1 }, prices, 0), 0);
});

test('calendar titles hide the name without consent and use correct Czech', () => {
    assert.equal(calendarTitle({ customer_name: 'Jan Novák', reserved_beds: 3, status: 'deposit_paid' }), 'Jan Novák (3 lůžka; potvrzeno)');
    assert.equal(calendarTitle({ customer_name: null, reserve_whole: true, reserved_beds: 1, status: 'pending' }), 'Obsazeno (celá chata; rezervace)');
    assert.deepEqual([1, 2, 5, 0].map(bedsText), ['1 lůžko', '2 lůžka', '5 lůžek', '0 lůžek']);
});

test('the form says what is missing and never calls the cabin full when availability did not load', () => {
    const ready = { unavailable: false, nights: 2, availableBeds: 5, guests: 3 };

    assert.equal(missingStep(ready), '');
    assert.match(missingStep({ ...ready, nights: 0 }), /den příjezdu/);
    assert.match(missingStep({ ...ready, availableBeds: 0 }), /obsazená/);
    assert.match(missingStep({ ...ready, guests: 0 }), /alespoň jednoho hosta/);
    assert.match(missingStep({ ...ready, guests: 6 }), /jen 5 lůžek/);
    assert.match(missingStep({ unavailable: true, nights: 2, availableBeds: 0, guests: 0 }), /nepodařilo načíst/);
});
