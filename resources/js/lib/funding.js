// Vero Clinics — how an asset purchase is paid for. The same rules the server uses (app/Support/FundingMath.php), so the form can fill the rows
// and show whether they add up while the person types. Both are checked against ONE hand-written answer sheet: tests/Fixtures/funding_cases.json.

const r2 = (n) => Math.round((Number(n) + Number.EPSILON) * 100) / 100;

/** 2027-01-31 + 1 month = 2027-02-28: the day stays inside shorter months. */
export function addMonths(date, months) {
    const [y, m, d] = date.slice(0, 10).split('-').map(Number);
    const index = y * 12 + (m - 1) + months;
    const y2 = Math.floor(index / 12);
    const m2 = (index % 12) + 1;
    const last = new Date(Date.UTC(y2, m2, 0)).getUTCDate();

    return `${String(y2).padStart(4, '0')}-${String(m2).padStart(2, '0')}-${String(Math.min(d, last)).padStart(2, '0')}`;
}

export function addDays(date, days) {
    const [y, m, d] = date.slice(0, 10).split('-').map(Number);
    const t = new Date(Date.UTC(y, m - 1, d + days));

    return t.toISOString().slice(0, 10);
}

/** The rows of a payment plan as amounts, oldest first; `problem` is 'empty', 'negative' or 'sum' (the rows do not add up to the total). */
export function planAmounts(total, rows) {
    total = r2(total);
    if (!rows.length) return { rows: [], problem: 'empty', sum: 0, diff: total };

    const out = [];
    for (const r of rows) {
        const v = Number(r.value);
        if (!(v > 0)) return { rows: [], problem: 'negative', sum: 0, diff: total };
        out.push({ due_date: r.due_date, amount: r.mode === 'percent' ? r2((total * v) / 100) : r2(v) });
    }

    out.sort((a, b) => (a.due_date < b.due_date ? -1 : a.due_date > b.due_date ? 1 : 0));
    const sum = r2(out.reduce((a, r) => a + r.amount, 0));
    let diff = r2(total - sum);
    if (Math.abs(diff) > 0.02) return { rows: out, problem: 'sum', sum, diff };
    if (Math.abs(diff) > 0.004) { out[out.length - 1].amount = r2(out[out.length - 1].amount + diff); diff = 0; }

    return { rows: out, problem: null, sum: r2(out.reduce((a, r) => a + r.amount, 0)), diff: 0 };
}

/** Equal installments: split evenly, the last takes what is left; every N days or months from the first date. */
export function equalRows(total, count, firstDue, unit, every) {
    count = Math.max(1, Number(count) || 1);
    const each = r2(total / count);
    const rows = [];
    let sum = 0;
    for (let i = 0; i < count; i++) {
        const amount = i === count - 1 ? r2(total - sum) : each;
        sum = r2(sum + amount);
        rows.push({ due_date: unit === 'days' ? addDays(firstDue, every * i) : addMonths(firstDue, every * i), amount });
    }

    return rows;
}

/** A payment plan row for each equal installment, as the form keeps them (a fixed amount each). */
export function equalPlanRows(total, count, firstDue, unit, every) {
    return equalRows(total, count, firstDue, unit, every).map((r) => ({ mode: 'amount', value: r.amount, due_date: r.due_date }));
}

/** Equal loan repayments: the principal and the total interest each split evenly, the last row taking what is left. */
export function equalLoanRows(loan, totalInterest, count, firstDue, everyMonths) {
    const p = equalRows(loan, count, firstDue, 'months', everyMonths);
    const i = equalRows(totalInterest, count, firstDue, 'months', everyMonths);

    return p.map((r, k) => ({ due_date: r.due_date, principal: r.amount, interest: i[k].amount }));
}

/** Check a loan's repayment rows: the principals must add up to the loan. */
export function loanSum(loan, rows) {
    const principal = r2(rows.reduce((a, r) => a + (Number(r.principal) || 0), 0));
    const interest = r2(rows.reduce((a, r) => a + (Number(r.interest) || 0), 0));

    return { principal, interest, diff: r2(loan - principal), ok: rows.length > 0 && Math.abs(r2(loan - principal)) <= 0.004 };
}

/** What has been paid, shared between the installments oldest first. */
export function allocate(amounts, paid) {
    let left = Math.max(0, r2(paid));

    return amounts.map((a) => {
        a = r2(a);
        const part = Math.min(a, left);
        left = r2(left - part);

        return { amount: a, paid: part, remaining: r2(a - part) };
    });
}
