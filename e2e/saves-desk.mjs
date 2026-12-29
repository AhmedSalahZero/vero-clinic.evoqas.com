// The front desk and the doctor's room: patients, appointments, the queue, the visit.
import { DEMO, NOW, R, TAG, TODAY, ago, ahead, day, last, mine, one, pdf, sql, workday } from './saves-core.mjs';

export default async function () {
    const patient = () => mine('patients', `name='Saved Patient ${TAG}'`);
    await R('POST patients', { by: 'reception', body: () => ({ name: `Saved Patient ${TAG}`, gender: 'F', phone: `012${TAG}11`, payer_type: 'cash' }), count: ['patients'], bad: [[{ name: '', phone: '', gender: '' }, ['name', 'phone', 'gender']], [{ email: 'x', date_of_birth: ahead(5) }, ['email', 'date_of_birth']]], vue: 'Pages/Patients/Form' });
    await R('PATCH patients/{patient}', { by: 'reception', path: () => `/patients/${patient()}`, body: () => ({ name: `Saved Patient ${TAG}`, gender: 'F', phone: `012${TAG}11`, address: 'New street' }), after: [`select address from patients where name='Saved Patient ${TAG}'`, 'New street'], bad: [[{ phone: '' }, ['phone']]], vue: 'Pages/Patients/Form' });
    await R('POST patients/{patient}/documents', { by: 'doctor', deny: ['pharmacy', 'reception'], path: () => `/patients/${patient()}/documents`, file: pdf('file'), count: ['patient_documents'], bad: [[null, ['file']]], vue: 'Pages/Patients/Show' });
    await R('DELETE patients/{patient}/documents/{document}', { by: 'doctor', deny: ['pharmacy', 'reception'], path: () => `/patients/${patient()}/documents/${last('patient_documents')}`, count: ['patient_documents'], rows: -1 });
    await R('POST patients/{patient}/payer', { by: 'reception', deny: ['pharmacy', 'doctor'], path: () => `/patients/${patient()}/payer`, body: () => ({ payer_type: 'insurance', insurer_id: Number(mine('insurers')), member_number: 'M-1', starts_on: TODAY }), after: ['select payer_type from patients order by id desc limit 1', 'insurance'], bad: [[{ insurer_id: null }, ['insurer_id']], [{ starts_on: ahead(3) }, ['starts_on']]], vue: 'Pages/Patients/Show' });

    // ── appointments ──
    const when = workday(3), book = (time) => ({ patient_id: Number(patient()), doctor_id: 4, service_id: 1, branch_id: 1, date: when, time, duration_minutes: 20 });
    const booking = (time) => mine('appointments', `starts_at='${when} ${time}:00'`);
    await R('POST appointments', { by: 'reception', body: () => book('12:00'), count: ['appointments'], bad: [[{ patient_id: null, doctor_id: null, time: '' }, ['patient_id', 'doctor_id', 'time']]], vue: 'Components/AppointmentModal' });
    await R('PATCH appointments/{appointment}', { by: 'reception', path: () => `/appointments/${booking('12:00')}`, body: () => book('12:40'), after: [`select count(*) from appointments where starts_at='${when} 12:40:00'`, 1], bad: [[{ time: '' }, ['time']]], vue: 'Components/AppointmentModal' });
    await R('POST appointments/{appointment}/cancel', { by: 'reception', path: () => `/appointments/${booking('12:40')}/cancel`, body: () => ({ reason: 'Travelling' }), after: [`select status from appointments where starts_at='${when} 12:40:00'`, 'cancelled'] });
    // one that was due this morning
    const early = () => { sql(`insert into appointments (company_id,branch_id,patient_id,doctor_id,starts_at,ends_at,duration_minutes,status,created_at) select 1,1,${patient() || 1},4,'${ago(1)} 12:00:00','${ago(1)} 12:20:00',20,'booked',now() from companies where id=1 limit 1`); return last('appointments'); };
    let missed; missed = early();
    const m = missed || mine('appointments', "status='noshow'");
    if (missed) await R('POST appointments/{appointment}/noshow', { by: 'reception', path: () => `/appointments/${m}/noshow`, after: [`select status from appointments where id=${m}`, 'noshow'] });
    await R('POST appointments/{appointment}/called', { by: 'reception', path: () => `/appointments/${m}/called`, after: [`select noshow_called_at is not null from appointments where id=${m}`, 1] });
    await R('POST appointments/waiting', { by: 'reception', body: () => ({ patient_id: Number(patient()), doctor_id: 4, note: 'Any morning' }), count: ['waiting_entries'], bad: [[{ patient_id: null }, ['patient_id']]], vue: 'Pages/Appointments/Index' });
    await R('DELETE appointments/waiting/{waiting}', { by: 'reception', path: () => `/appointments/waiting/${last('waiting_entries', `patient_id=${patient()}`)}`, after: [`select count(*) from waiting_entries where status='open' and patient_id=${patient()}`, 0] });

    // ── the queue ──
    const entry = () => mine('queue_entries', `patient_id=${patient()}`);
    await R('POST queue/checkin', { by: 'reception', body: () => ({ patient_id: Number(patient()), doctor_id: 4, service_id: 1 }), count: ['queue_entries'], bad: [[{ patient_id: null, doctor_id: null }, ['patient_id', 'doctor_id']]], vue: 'Pages/Queue/Index' });
    await R('POST queue/{entry}/leave', { by: 'reception', path: () => `/queue/${entry()}/leave`, after: [`select status from queue_entries where patient_id=${patient()} order by id desc limit 1`, 'left'] });
    await R('POST queue/{entry}/move', { by: 'reception', path: () => `/queue/${mine('queue_entries', "branch_id=1 and status='waiting'") ?? 0}/move`, after: null, body: () => ({}), many: false });
    const again = await (await import('./saves-core.mjs')).send('nurse', 'POST', '/queue/checkin', { patient_id: Number(patient()), doctor_id: 4, service_id: 1 });
    if (again[0].status >= 400) console.log(`   second check-in: ${JSON.stringify(again[0]).slice(0, 200)}`);

    // ── the visit ──
    const visit = () => mine('visits', `patient_id=${patient()}`), v = () => `/visits/${visit()}`;
    await R('POST queue/{entry}/visit', { by: 'doctor', deny: ['pharmacy', 'reception'], path: () => `/queue/${entry()}/visit`, count: ['visits'] });
    await R('PATCH visits/{visit}', { by: 'doctor', deny: ['pharmacy', 'reception'], json: true, path: v, body: () => ({ chief_complaint: 'Cough', plan: 'Rest', follow_up_days: 7 }), after: [`select chief_complaint from visits order by id desc limit 1`, 'Cough'], bad: [[{ follow_up_days: 9999 }, ['follow_up_days']]], vue: 'Pages/Visits/Show' });
    await R('POST visits/{visit}/vitals', { by: 'nurse', deny: ['pharmacy', 'reception'], path: () => `${v()}/vitals`, body: () => ({ bp_systolic: 120, bp_diastolic: 80, pulse: 70 }), count: ['visit_vitals'], bad: [[{ pulse: 999 }, ['pulse']]], vue: 'Pages/Visits/Show' });
    await R('POST visits/{visit}/diagnoses', { by: 'doctor', deny: ['pharmacy', 'reception'], path: () => `${v()}/diagnoses`, body: () => ({ name: 'Bronchitis' }), count: ['visit_diagnoses'], bad: [[{ name: '' }, ['name']]], vue: 'Pages/Visits/Show' });
    await R('DELETE visits/{visit}/diagnoses/{diagnosis}', { by: 'doctor', deny: ['pharmacy', 'reception'], path: () => `${v()}/diagnoses/${last('visit_diagnoses')}`, count: ['visit_diagnoses'], rows: -1 });
    await R('PUT visits/{visit}/prescriptions', { by: 'doctor', deny: ['pharmacy', 'reception'], json: true, path: () => `${v()}/prescriptions`, body: () => ({ items: [{ drug: 'Amoxicillin 500', dose: '1', frequency: '3 a day', duration: '7 days' }] }), count: ['visit_prescriptions'], bad: [[{ items: [{ drug: '' }] }, ['items']]] });
    await R('POST visits/{visit}/prescription/printed', { by: 'doctor', deny: ['pharmacy', 'reception'], json: true, many: true, path: () => `${v()}/prescription/printed` });
    await R('PUT visits/{visit}/orders', { by: 'doctor', deny: ['pharmacy', 'reception'], json: true, path: () => `${v()}/orders`, body: () => ({ service_ids: [18] }), count: ['visit_orders'], bad: [[{ service_ids: [1] }, ['service_ids']]] });
    await R('PUT visits/{visit}/services', { by: 'doctor', deny: ['pharmacy', 'reception'], json: true, path: () => `${v()}/services`, body: () => ({ items: [{ service_id: 1, quantity: 1 }, { service_id: 5, quantity: 2 }] }), after: [`select concat(count(*),'/',sum(quantity*unit_price)) from visit_services where visit_id=${visit() ?? 0}`, '2/1050.00'], bad: [[{ items: [{ service_id: 1, quantity: 0 }] }, ['items']]] });
    sql(`update queue_entries set status='inconsult' where id=${entry()}`);      // the desk has sent him in
    await R('POST visits/{visit}/finish', { by: 'doctor', deny: ['pharmacy', 'reception'], path: () => `${v()}/finish`, after: [`select status from visits where id=${visit() ?? 0}`, 'finished'] });
    await R('POST visits/{visit}/reopen', { by: 'doctor', deny: ['pharmacy', 'reception'], path: () => `${v()}/reopen`, after: [`select status from visits where id=${visit() ?? 0}`, 'open'] });
}
