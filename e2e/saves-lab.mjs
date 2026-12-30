// The laboratory and radiology.
import { R, last, mine, pdf } from './saves-core.mjs';

export default async function () {
    const inv = (kind = 'lab') => mine('investigations', `kind='${kind}' and visit_id is null`), at = () => `/investigations/${inv()}`, no = ['pharmacy', 'reception'];
    await R('PUT lab/tests/{service}', { by: 'lab', deny: ['pharmacy', 'doctor'], path: () => '/lab/tests/19', body: () => ({ fields: [{ name: 'HbA1c', unit: '%', ref_low: 4, ref_high: 5.6 }] }), after: ['select concat(count(*),max(ref_high)+0) from service_result_fields where service_id=19', '15.6000'], bad: [[{ fields: [{ name: '' }] }, ['fields']], [{ fields: [{ name: 'X', ref_low: 'abc' }] }, ['fields']]], vue: 'Pages/Investigations/Tests' });
    await R('POST lab', { by: 'lab', deny: ['pharmacy', 'cashier'], body: () => ({ patient_id: 1, service_id: 19 }), count: ['investigations'], bad: [[{ patient_id: null, service_id: null }, ['patient_id', 'service_id']]], vue: 'Pages/Investigations/Index' });
    await R('POST investigations/{investigation}/start', { by: 'lab', deny: no, path: () => `${at()}/start`, after: [`select status<>'requested' from investigations where id=${'(select max(id) from investigations where kind=\'lab\' and visit_id is null)'}`, 1] });
    await R('PUT investigations/{investigation}', { by: 'lab', deny: no, path: at, body: () => ({ values: { [last('investigation_results', `investigation_id=${inv()}`)]: '7.1' }, comment: 'High' }), after: ['select value from investigation_results order by id desc limit 1', '7.1'], bad: [[{ external: true, external_cost: 'abc' }, ['external_cost']]], vue: 'Pages/Investigations/Show' });
    await R('POST investigations/{investigation}/files', { by: 'lab', deny: no, path: () => `${at()}/files`, file: pdf('file'), count: ['investigation_files'], bad: [[null, ['file']]], vue: 'Pages/Investigations/Show' });
    await R('DELETE investigations/{investigation}/files/{file}', { by: 'lab', deny: no, path: () => `${at()}/files/${last('investigation_files')}`, count: ['investigation_files'], rows: -1 });
    await R('POST investigations/{investigation}/release', { by: 'lab', deny: no, path: () => `${at()}/release`, body: () => ({ values: { [last('investigation_results', `investigation_id=${inv()}`)]: '7.1' }, comment: 'High' }), bad: [[{ values: { [last('investigation_results', `investigation_id=${inv() ?? 0}`) ?? 0]: '' }, comment: '' }, []]], after: ["select status from investigations where kind='lab' and visit_id is null order by id desc limit 1", 'released'] });
    await R('POST investigations/{investigation}/reopen', { by: 'lab', deny: no, path: () => `${at()}/reopen`, after: ["select status<>'released' from investigations where kind='lab' and visit_id is null order by id desc limit 1", 1] });
    await R('POST radiology', { by: 'lab', deny: ['pharmacy', 'cashier'], body: () => ({ patient_id: 1, service_id: 23 }), count: ['investigations'], bad: [[{ patient_id: null }, ['patient_id']]], vue: 'Pages/Investigations/Index' });
    await R('DELETE investigations/{investigation}', { by: 'lab', deny: no, path: () => `/investigations/${inv('rad')}`, count: ['investigations'], rows: -1 });
}
