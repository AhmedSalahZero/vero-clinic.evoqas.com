// @vitest-environment jsdom
// Vero Clinics — user form behaviour tests (run: npm test)
// Location: tests/js/userForm.spec.js
// The screen where an owner sets up a person: role, the screens that person may open, and — for doctors — the working week.
// The slot counts shown while the week is edited are checked against tests/Fixtures/schedule_cases.json, the SAME
// hand-written answer sheet the server's tests use, so the screen and the server cannot quietly drift apart.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { readFileSync } from 'node:fs';
import { button, click, ctx, lastCall, mount, pick, reset, submit, tick, type, ui } from './helpers.js';

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock());

const { default: Form } = await import('@/Pages/Users/Form.vue');
const sheet = JSON.parse(readFileSync('tests/Fixtures/schedule_cases.json', 'utf8'));

const roles = [{ value: 'receptionist', en: 'Receptionist', ar: 'موظف استقبال' }, { value: 'doctor', en: 'Doctor', ar: 'طبيب' }, { value: 'owner', en: 'Organization Owner', ar: 'مالك المنشأة' }, { value: 'branch_manager', en: 'Branch Manager', ar: 'مدير الفرع' }];
const groups = [
    { en: 'Front desk', ar: 'الاستقبال', items: [{ id: 'patients', en: 'Patients', ar: 'المرضى', off: false, icon: 'check' }, { id: 'appointments', en: 'Appointments', ar: 'المواعيد', off: false, icon: 'check' }, { id: 'queue', en: 'Queue', ar: 'الطابور', off: false, icon: 'check' }] },
    { en: 'Diagnostics', ar: 'التشخيص', items: [{ id: 'lab', en: 'Laboratory', ar: 'المعمل', off: true, icon: 'check' }] },
];
const role_defaults = { receptionist: ['patients', 'appointments', 'lab'], doctor: ['patients', 'queue'], owner: [], branch_manager: ['patients', 'appointments', 'queue'] };
const week = (day) => [0, 1, 2, 3, 4, 5, 6].map((d) => ({ day: d, ...(d === 5 ? { ...day, on: false } : day) }));
const fullDay = { on: true, from: '09:00', to: '17:00', break_from: null, break_to: null };
const doctor = (over = {}) => ({ specialty: 'Cardiology', specialty_ar: 'القلب', color: 'c2', slot_minutes: 20, schedule: week(fullDay), ...over });
const props = (over = {}) => ({ roles, branch_list: [], limit: { used: 2, max: 5 }, needs_password: true, groups, role_defaults, doctor: doctor(), leaves: [], slot_choices: [10, 15, 20, 30, 45, 60], user: null, ...over });
const person = (over = {}) => ({ id: 9, name: 'Dr. Layla', email: 'l@x.test', phone: null, role: 'doctor', branch_id: null, language: 'en', permissions: ['patients'], is_me: false, ...over });
const days = (el) => [...el.querySelectorAll('.sched-row')];
const slotsOf = (row) => Number(row.querySelector('.cnt')?.textContent.replace(/\D/g, '') ?? 0);
const weekTotal = (el) => Number(el.textContent.match(new RegExp(ui.en.ds_week_total.replace(':n', '(\\d+)')))[1]);
const pickRole = (el, label) => click([...el.querySelectorAll('button.rolepick')].find((b) => b.textContent.includes(label)));
const ticked = (el) => [...el.querySelectorAll('button.permitem.on')].map((b) => b.textContent.trim());
const summary = (el) => el.querySelector('.bd.info.nodot').textContent;

beforeEach(reset);

describe('the number of bookable slots shown for a working day', () => {
    // Saturday (6) carries the day under test; the rest of the week is off, so the weekly total is that day alone.
    for (const c of sheet.slots) {
        it(`${c.name}: ${c.count} slots of ${c.slot} minutes`, async () => {
            const schedule = [0, 1, 2, 3, 4, 5, 6].map((d) => ({ day: d, ...(d === 6 ? c.day : { ...fullDay, on: false }) }));
            const el = await mount(Form, props({ user: person(), doctor: doctor({ slot_minutes: c.slot, schedule }) }));
            expect(weekTotal(el)).toBe(c.count);
            const sat = days(el).find((r) => !r.classList.contains('off'));
            if (c.day.on) expect(slotsOf(sat)).toBe(c.count);
            else expect(sat).toBeUndefined();
        });
    }

    it(`the default week (Saturday to Thursday, 20 minutes) is ${sheet.default_week.slots_per_week_at_20_minutes} slots`, async () => {
        const el = await mount(Form, props({ user: person() }));
        expect(weekTotal(el)).toBe(sheet.default_week.slots_per_week_at_20_minutes);
    });
});

describe('editing the working week', () => {
    it('switching a day off removes its slots from the weekly total', async () => {
        const el = await mount(Form, props({ user: person() }));
        expect(weekTotal(el)).toBe(144);
        await click(days(el)[0].querySelector('button.sw'));              // the first row is Saturday
        expect(weekTotal(el)).toBe(120);
        expect(days(el)[0].classList.contains('off')).toBe(true);
        expect(days(el)[0].querySelector('.cnt')).toBeNull();
    });

    it('typing a lunch break updates the day at once: 24 slots become 21', async () => {
        const el = await mount(Form, props({ user: person() }));
        const times = days(el)[0].querySelectorAll('input[type=time]');   // from, to, break from, break to
        await type(times[2], '13:00'); await type(times[3], '14:00');
        expect(slotsOf(days(el)[0])).toBe(21);
        expect(weekTotal(el)).toBe(141);
    });

    it('a longer appointment length gives fewer slots in every working day', async () => {
        const el = await mount(Form, props({ user: person() }));
        await pick([...el.querySelectorAll('select')].find((x) => [...x.options].some((o) => o.value === '45')), '30');   // the slot-length list
        expect(slotsOf(days(el)[0])).toBe(16);
        expect(weekTotal(el)).toBe(96);
    });

    it('a day that ends before it starts has no slots (the server will explain why)', async () => {
        const el = await mount(Form, props({ user: person() }));
        const times = days(el)[0].querySelectorAll('input[type=time]');
        await type(times[0], '17:00'); await type(times[1], '09:00');
        expect(slotsOf(days(el)[0])).toBe(0);
    });

    it('shows the server\'s complaint about a day\'s end time', async () => {
        ctx.errors = { 'doctor.schedule.6.to': 'The end must be after the start' };
        const el = await mount(Form, props({ user: person() }));
        expect(el.textContent).toContain('The end must be after the start');
    });
});

describe('when the working-week section appears', () => {
    it('for a doctor', async () => {
        const el = await mount(Form, props({ user: person() }));
        expect(el.textContent).toContain(ui.en.ds_card);
    });

    it('not for a receptionist', async () => {
        const el = await mount(Form, props({ user: person({ role: 'receptionist' }) }));
        expect(el.textContent).not.toContain(ui.en.ds_card);
    });

    it('choosing the Doctor role on a new person brings it in, choosing Receptionist takes it away', async () => {
        const el = await mount(Form, props({ user: null }));
        expect(el.textContent).not.toContain(ui.en.ds_card);
        await pickRole(el, 'Doctor');
        expect(el.textContent).toContain(ui.en.ds_card);
        await pickRole(el, 'Receptionist');
        expect(el.textContent).not.toContain(ui.en.ds_card);
    });

    it('an owner or branch manager who also sees patients is treated as a doctor too', async () => {
        const el = await mount(Form, props({ user: person({ role: 'owner', sees_patients: false }) }));
        expect(el.textContent).not.toContain(ui.en.ds_card);
        await click(el.querySelector('span.sw[role=switch]'));
        expect(el.textContent).toContain(ui.en.ds_card);
    });

    it('the "sees patients" option exists only for the roles that may have it', async () => {
        const manager = await mount(Form, props({ user: person({ role: 'owner' }) }));
        expect(manager.textContent).toContain(ui.en.us_sees_patients);
        reset();
        const desk = await mount(Form, props({ user: person({ role: 'receptionist' }) }));
        expect(desk.textContent).not.toContain(ui.en.us_sees_patients);
    });

    it('leave can be added only for a doctor who is already saved', async () => {
        const fresh = await mount(Form, props({ user: null }));
        await pickRole(fresh, 'Doctor');
        expect(fresh.textContent).toContain(ui.en.ds_leave_after_save);
        reset();
        const saved = await mount(Form, props({ user: person() }));
        expect(saved.textContent).toContain(ui.en.ds_leave_add);
    });
});

describe('leave', () => {
    it('sends the dates and reason for this doctor, and clears the boxes after it is accepted', async () => {
        const el = await mount(Form, props({ user: person() }));
        const dates = [...el.querySelectorAll('input[type=date]')];
        await type(dates[0], '2026-12-20'); await type(dates[1], '2026-12-27');
        const reason = [...el.querySelectorAll('.fld.full input.inp')].pop();
        await type(reason, 'Conference');
        await click(button(el, ui.en.ds_leave_add));
        expect(lastCall('/users/9/leaves').data).toEqual({ starts_on: '2026-12-20', ends_on: '2026-12-27', reason: 'Conference' });
        lastCall('/users/9/leaves').options.onSuccess(); await tick();
        expect(dates[0].value).toBe('');
    });
});

describe('role and the screens a person may open', () => {
    it('choosing a role ticks its starting set, leaving out screens whose module is switched off', async () => {
        const el = await mount(Form, props());
        expect(ticked(el).length).toBe(2);                                // receptionist: patients + appointments; "lab" is off, so it is left out
        expect(summary(el)).toBe(ui.en.screens_ticked.replace(':n', '2').replace(':m', '3'));
        await pickRole(el, 'Branch Manager');
        expect(ticked(el).length).toBe(3);
        expect(summary(el)).toBe(ui.en.screens_ticked.replace(':n', '3').replace(':m', '3'));
    });

    it('a screen can be ticked and unticked one by one; a module that is off cannot be ticked', async () => {
        const el = await mount(Form, props());
        const queue = [...el.querySelectorAll('button.permitem')].find((b) => b.textContent.includes('Queue'));
        await click(queue);
        expect(queue.getAttribute('aria-checked')).toBe('true');
        await click(queue);
        expect(queue.getAttribute('aria-checked')).toBe('false');
        const lab = [...el.querySelectorAll('button.permitem')].find((b) => b.textContent.includes('Laboratory'));
        expect(lab.disabled).toBe(true);
    });

    it('"select all" and "clear all" work on one group and report x / y', async () => {
        const el = await mount(Form, props());
        const group = el.querySelector('section.permgrp');
        expect(group.querySelector('header .xs').textContent).toBe('2 / 3');
        await click(button(group, ui.en.select_all));
        expect(group.querySelector('header .xs').textContent).toBe('3 / 3');
        await click(button(group, ui.en.clear_all));
        expect(group.querySelector('header .xs').textContent).toBe('0 / 3');
    });

    it('"back to the role\'s set" undoes the changes made for this person', async () => {
        const el = await mount(Form, props());
        await click(button(el.querySelector('section.permgrp'), ui.en.clear_all));
        expect(ticked(el).length).toBe(0);
        await click(button(el, ui.en.reset_to_role));
        expect(ticked(el).length).toBe(2);
    });

    it('an owner has every screen, so there is nothing to tick', async () => {
        const el = await mount(Form, props({ user: person({ role: 'owner' }) }));
        expect(el.textContent).toContain(ui.en.admin_full_access);
        expect(el.querySelectorAll('button.permitem').length).toBe(0);
    });

    it('a person cannot change their own role', async () => {
        const el = await mount(Form, props({ user: person({ role: 'owner', is_me: true }) }));
        const others = [...el.querySelectorAll('button.rolepick')].filter((b) => b.getAttribute('aria-checked') === 'false');
        expect(others.length).toBeGreaterThan(0);
        expect(others.every((b) => b.disabled)).toBe(true);
    });
});

describe('the user limit', () => {
    it('shows how full the plan is, and warns at 90% or more', async () => {
        const half = await mount(Form, props({ limit: { used: 3, max: 5 } }));
        expect(half.textContent).toContain(ui.en.users_in_use.replace(':used', '3').replace(':max', '5'));
        expect(half.querySelector('.pbar i').style.width).toBe('60%');
        expect(half.querySelector('.pbar i').classList.contains('hot')).toBe(false);
        reset();
        const nearly = await mount(Form, props({ limit: { used: 9, max: 10 } }));
        expect(nearly.querySelector('.pbar i').classList.contains('hot')).toBe(true);
    });

    it('adding a person is blocked when the plan is full, but editing one is not', async () => {
        const add = await mount(Form, props({ limit: { used: 5, max: 5 } }));
        expect(add.textContent).toContain(ui.en.limit_reached_note);
        expect(button(add, ui.en.save_user).disabled).toBe(true);
        reset();
        const edit = await mount(Form, props({ limit: { used: 5, max: 5 }, user: person({ role: 'receptionist' }) }));
        expect(button(edit, ui.en.save_user).disabled).toBe(false);
    });
});

describe('saving', () => {
    it('a new person is created with POST, with the starting screens of their role', async () => {
        const el = await mount(Form, props());
        await submit(el.querySelector('form'));
        expect(lastCall('/users').method).toBe('post');
        expect(lastCall('/users').data).toMatchObject({ role: 'receptionist', permissions: ['patients', 'appointments'] });
    });

    it('an existing person is saved with PATCH to their own address', async () => {
        const el = await mount(Form, props({ user: person({ role: 'receptionist', permissions: ['patients'] }) }));
        await click(button(el.querySelector('section.permgrp'), ui.en.select_all));
        await submit(el.querySelector('form'));
        expect(lastCall('/users/9').method).toBe('patch');
        expect(lastCall('/users/9').data.permissions.sort()).toEqual(['appointments', 'patients', 'queue']);
    });

    it('a saved person\'s ticks that belong to a module now off are not sent back', async () => {
        const el = await mount(Form, props({ user: person({ role: 'receptionist', permissions: ['patients', 'lab'] }) }));
        await submit(el.querySelector('form'));
        expect(lastCall('/users/9').data.permissions).toEqual(['patients']);
    });
});

describe('Arabic', () => {
    it('shows the slot count in Western digits', async () => {
        ctx.locale = 'ar';
        const el = await mount(Form, props({ user: person() }));
        expect(el.textContent).toContain(ui.ar.ds_week_total.replace(':n', '144'));
    });
});

describe('leave, language and branch', () => {
    const language = (el) => [...el.querySelectorAll('select')].find((s) => [...s.options].some((o) => o.value === 'ar')).value;

    it('an owner or a manager who sees patients gets the leave fields once saved; a new person does not', async () => {
        for (const role of ['owner', 'branch_manager', 'doctor']) {
            const el = await mount(Form, props({ user: person({ role, sees_patients: role !== 'doctor' }) }));
            expect(el.textContent, role).toContain(ui.en.ds_leave_add);
            reset();
        }
        const el = await mount(Form, props({ user: person({ role: 'owner', sees_patients: false }) }));
        expect(el.textContent).not.toContain(ui.en.ds_leave_add);
    });

    it('a leave says how many patients are still booked in it', async () => {
        const leave = (id, booked) => ({ id, starts_on: '2026-11-17', ends_on: '2026-11-19', reason: null, booked });
        const el = await mount(Form, props({ user: person(), leaves: [leave(1, 2), leave(2, 0)] }));
        expect([...el.querySelectorAll('[data-booked]')].map((b) => b.textContent)).toEqual([ui.en.ds_leave_booked_row.replace(':n', '2')]);
    });

    it('a new person starts in the language of the clinic, a saved one keeps his own', async () => {
        expect(language(await mount(Form, props({ default_language: 'ar' })))).toBe('ar');
        reset();
        expect(language(await mount(Form, props({ user: person(), default_language: 'ar' })))).toBe('en');
    });

    it('the branch that was switched off is marked', async () => {
        const el = await mount(Form, props({ user: person({ branch_id: 2 }), branch_list: [{ id: 1, name: 'Main', is_active: true }, { id: 2, name: 'Old', is_active: false }] }));
        expect(el.textContent).toContain(`Old · ${ui.en.inactive}`);
        expect(el.textContent).not.toContain(`Main · ${ui.en.inactive}`);
    });
});
