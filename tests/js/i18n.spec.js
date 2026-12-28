// Vero Clinics — screen words tests (run: npm test)
// Location: tests/js/i18n.spec.js
// English and Arabic must have exactly the same words, nothing empty, the same :placeholders,
// and every word a screen asks for with t('...') must exist.
import { describe, expect, it } from 'vitest';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';

/** Reads the flat  'key' => 'text',  list of lang/xx/ui.php without needing PHP. */
function words(lang) {
    const text = readFileSync(`lang/${lang}/ui.php`, 'utf8');
    const out = {};
    for (const m of text.matchAll(/^\s*'([a-z0-9_]+)'\s*=>\s*(?:'((?:[^'\\]|\\.)*)'|"((?:[^"\\]|\\.)*)")\s*,/gm)) {
        out[m[1]] = (m[2] ?? m[3]).replace(/\\'/g, "'");
    }
    return out;
}

const en = words('en');
const ar = words('ar');

function sources(dir, found = []) {
    for (const name of readdirSync(dir)) {
        const path = join(dir, name);
        if (statSync(path).isDirectory()) sources(path, found);
        else if (/\.(vue|js)$/.test(name)) found.push(path);
    }
    return found;
}

describe('English and Arabic words', () => {
    it('are read correctly', () => {
        expect(Object.keys(en).length).toBeGreaterThan(80);
    });

    it('have exactly the same keys', () => {
        expect(Object.keys(ar).sort()).toEqual(Object.keys(en).sort());
    });

    it('are never empty', () => {
        for (const [k, v] of [...Object.entries(en), ...Object.entries(ar)]) {
            expect(v.trim(), k).not.toBe('');
        }
    });

    it('use the same :placeholders in both languages', () => {
        const names = (s) => [...s.matchAll(/:([a-z_]+)/g)].map((m) => m[1]).sort();
        for (const k of Object.keys(en)) expect(names(ar[k]), k).toEqual(names(en[k]));
    });

    it('Arabic is really Arabic (not left in English)', () => {
        const same = Object.keys(en).filter((k) => ar[k] === en[k] && /[A-Za-z]{4,}/.test(en[k]));
        // brand names and codes may legitimately match; anything else is an untranslated word
        expect(same.filter((k) => !['app_name'].includes(k))).toEqual([]);
    });
});

describe('words built from a prefix', () => {
    it('every clinic type in the create form has its words', () => {
        const vue = readFileSync('resources/js/Pages/Platform/OrganizationCreate.vue', 'utf8');
        const list = vue.match(/v-for="k in \[([^\]]+)\]"/)[1];
        const types = [...list.matchAll(/'([a-z]+)'/g)].map((m) => m[1]);
        expect(types.length).toBeGreaterThanOrEqual(5);
        for (const k of types) {
            expect(en[`type_${k}`], `type_${k} (en)`).toBeTruthy();
            expect(ar[`type_${k}`], `type_${k} (ar)`).toBeTruthy();
        }
    });
});

describe('every word a screen asks for exists', () => {
    it("t('key') in the screens", () => {
        const missing = [];
        for (const file of sources('resources/js')) {
            const code = readFileSync(file, 'utf8');
            if (file.endsWith('useT.js')) continue;
            for (const m of code.matchAll(/\bt\(\s*'([a-z0-9_]+)'(?!\s*\+)/g)) {
                if (!(m[1] in en)) missing.push(`${file}: ${m[1]}`);
            }
        }
        expect(missing).toEqual([]);
    });

    it("every feature switch has its words (t('feat_' + key))", () => {
        const config = readFileSync('config/clinic.php', 'utf8');
        const block = config.slice(config.indexOf("'features' =>"), config.indexOf("'presets' =>"));
        const keys = [...block.matchAll(/^\s{8}'([a-z]+)' => \['icon'/gm)].map((m) => m[1]);
        expect(keys.length).toBe(13);
        for (const k of keys) {
            expect(en[`feat_${k}`], `feat_${k} (en)`).toBeTruthy();
            expect(ar[`feat_${k}`], `feat_${k} (ar)`).toBeTruthy();
        }
    });
});

describe('words built from a pattern', () => {
    // Some screens build a word from a prefix + a value, e.g. t('plan_' + plan). The static check above
    // cannot see those, so list every family here and make sure each member exists in both languages.
    const families = {
        sub_: ['active', 'expiring', 'suspended', 'lapsed'],
        kind_: ['created', 'renewed', 'changed'],
        pt_src_: ['walkin', 'referral', 'facebook', 'google', 'insurance_list'],
        pt_pay_: ['cash', 'insurance', 'corporate'],
        pt_f_: ['all', 'cash', 'insurance', 'corporate'],
        pt_tab_: ['ov', 'tl', 'mh', 'bill', 'doc'],
        pt_dup_: ['phone', 'nid', 'name'],
        inv_status_: ['draft', 'issued', 'cancelled'],
        inv_f_: ['all', 'draft', 'issued', 'unpaid', 'partial', 'paid', 'cancelled'],
        py_m_: ['cash', 'card', 'wallet', 'transfer', 'credit'],
        py_t_: ['payment', 'advance', 'credit_applied', 'refund'],
        py_status_: ['unpaid', 'partial', 'paid', 'insurer', 'free'],
        cn_settle_: ['cash', 'bank', 'credit'],
        cl_status_: ['draft', 'submitted', 'pending', 'approved', 'rejected', 'settled', 'cancelled'],
        cl_f_: ['all', 'draft', 'submitted', 'pending', 'approved', 'rejected', 'settled', 'cancelled'],
        cl_age_: ['current', 'd1_30', 'd31_60', 'd61_90', 'over_90'],
        cl_m_: ['transfer', 'cheque'],
        pk_f_: ['all', 'active', 'partial', 'completed', 'expired', 'cancelled'],
        pk_state_: ['active', 'partial', 'completed', 'expired', 'cancelled'],
        ins_type_: ['insurance', 'corporate'],
        ins_c_state_: ['active', 'upcoming', 'expired', 'switched_off'],
        vs_tab_: ['c', 'o', 'r', 'b'],
        qu_col_: ['waiting', 'vitals', 'inconsult', 'billing', 'done'],
        qu_act_: ['waiting', 'vitals', 'inconsult', 'billing'],
        ap_legend_: ['booked', 'inconsult', 'done', 'noshow'],
        ap_status_: ['booked', 'arrived', 'inconsult', 'done', 'noshow', 'cancelled'],
        ap_problem_: ['past', 'on_leave', 'day_off', 'outside_hours', 'doctor_busy', 'patient_busy'],
        sv_cat_: ['cons', 'proc', 'dent', 'derm', 'lab', 'rad', 'vac'],
        ds_problem_: ['end_before_start', 'break_incomplete', 'break_backwards', 'break_outside'],
        tab_: ['org', 'branches', 'accounting'],
        month_: Array.from({ length: 12 }, (_, i) => String(i + 1)),
        country_: ['eg', 'sa', 'ae', 'kw', 'qa', 'bh', 'om', 'jo', 'lb', 'other'],
        type_: ['general', 'dental', 'pediatrics', 'dermatology', 'physio', 'other'],
        ev_: ['user_invited', 'user_updated', 'user_deactivated', 'user_reactivated', 'user_invitation_resent', 'settings_updated',
            'branch_created', 'branch_updated', 'branch_deactivated', 'setup_updated', 'org_created', 'org_suspended', 'org_reactivated', 'plan_changed',
            'org_entered', 'org_exited', 'org_deleted', 'org_updated',
            'package_created', 'package_sell', 'package_session', 'package_session_voided', 'package_cancelled', 'package_expired', 'package_template_created', 'package_template_updated',
            'claim_created', 'claim_submitted', 'claim_pending', 'claim_responded', 'claim_resubmitted', 'claim_released', 'claim_deleted', 'claim_payment', 'claim_payment_voided', 'claim_writeoff',
            'payment_received', 'payment_advance', 'payment_refunded', 'payment_voided', 'shift_opened', 'shift_closed', 'alert_acknowledged', 'credit_note_issued',
            'invoice_created', 'invoice_issued', 'invoice_reopened', 'invoice_cancelled', 'invoice_discount_approved', 'invoice_deleted',
            'insurer_created', 'insurer_updated', 'contract_created', 'contract_updated',
            'visit_started', 'visit_vitals', 'visit_finished', 'visit_reopened', 'visit_rx_printed',
            'queue_checked_in', 'queue_moved', 'queue_left',
            'appointment_booked', 'appointment_rescheduled', 'appointment_cancelled', 'appointment_noshow', 'appointment_called', 'waiting_added', 'waiting_removed',
            'service_created', 'service_updated', 'doctor_schedule_updated', 'doctor_leave_added', 'doctor_leave_removed',
            'patient_created', 'patient_updated', 'patient_viewed', 'patient_document_added', 'patient_document_removed', 'subscription_renewed', 'subscription_changed'],
    };

    for (const [prefix, members] of Object.entries(families)) {
        it(`${prefix}* exists in English and Arabic`, () => {
            for (const m of members) {
                expect(en[prefix + m], `English ${prefix}${m}`).toBeTruthy();
                expect(ar[prefix + m], `Arabic ${prefix}${m}`).toBeTruthy();
            }
        });
    }
});

describe('placeholders', () => {
    it('no :placeholder is the start of another one in the same sentence (":to" would also eat ":total")', () => {
        for (const lang of [en, ar]) {
            for (const [key, text] of Object.entries(lang)) {
                const names = [...text.matchAll(/:([a-z_]+)/g)].map((m) => m[1]);
                for (const a of names) {
                    for (const b of names) {
                        if (a !== b) expect(b.startsWith(a), `${key}: ":${a}" is the start of ":${b}"`).toBe(false);
                    }
                }
            }
        }
    });
});
