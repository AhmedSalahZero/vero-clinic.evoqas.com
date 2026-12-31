#!/usr/bin/env python3
"""
The golden month: December 2035 of a clinic with two branches, worked out by itself from the rules written in docs/.

It never reads the PHP code, the database or the site (GoldenScriptTest checks that). It writes month.json next to it:
  events   what people do, in order, with what they type (tests/Feature/Golden plays them through the real addresses)
  expect   after each event, what must be added to the books
  shots    what every screen must show at the end of some days

Run:  python3 tests/Fixtures/golden/make.py            writes month.json
      python3 tests/Fixtures/golden/make.py --print    prints it

The rule behind each number is named beside it: BR = BILLING_RULES, INV = INVOICES, CSH = CASHIER_AND_PAYMENTS, CLM = CLAIMS,
PKG = PACKAGES, OB = OPENING_BALANCES, EXP = EXPENSES_AND_BILLS, FA = FIXED_ASSETS, PAY = PAYROLL, COM = DOCTOR_COMMISSIONS,
TAX = AGING_AND_TAX, STM = FINANCIAL_STATEMENTS, END = MONTH_END_AND_YEAR_END, REP = REPORTS, DSH = DASHBOARDS, LAB = LAB_AND_RADIOLOGY.
"""
import json
import sys
from collections import OrderedDict, defaultdict
from datetime import date, timedelta
from decimal import ROUND_HALF_UP, Decimal
from pathlib import Path

VAT = Decimal(14)          # INV: 14% in Settings
WHT = Decimal(1)           # BR: 1% in Settings


def D(v):
    return Decimal(str(v))


def r2(v):
    return D(v).quantize(Decimal('0.01'), ROUND_HALF_UP)


def pound(v):
    """INV 5: the co-pay is rounded to the whole pound, halves up."""
    return D(v).quantize(Decimal('1'), ROUND_HALF_UP)


A = 'maadi'
B = 'heliopolis'

# chart of accounts: 1 what we own, 2 what we owe, 3 owners, 4 income, 5 costs
REVENUE = {'cons': '4010', 'proc': '4020', 'dent': '4030', 'derm': '4040', 'lab': '4050', 'rad': '4060'}
DISCOUNTS = '4090'
OTHER_INCOME = ['4100', '4110']
COST_OF_SERVICES = ['5000', '5010', '5020', '5100']      # STM: commissions and outside lab above gross profit (D-8)
OTHER_EXPENSE = ['5370', '5930', '5940']                 # STM: exchange losses, loss on selling, loan interest
FIXED = ['1300', '1310', '1390']
LONG_TERM = ['2500']


def money(method):
    """CSH: cash goes to the drawer (1000), card, wallet and transfer to the bank (1010)."""
    return '1000' if method == 'cash' else '1010'


# ── the books ────────────────────────────────────────────────────────────

events, expect = [], []
entries = []               # every entry: event, date, branch, lines, opening, closing
now = {'at': None}


def ev(at, who, do, **data):
    """One thing a person does. `at` is the moment, `who` signs in."""
    now['at'] = at
    events.append(OrderedDict(n=len(events), at=at, who=who, do=do, **data))
    expect.append([])
    return len(events) - 1


def today():
    return now['at'][:10]


def post(day, branch, lines, opening=False, closing=False):
    """lines: (account, debit, credit). Refuses to add an entry that does not balance."""
    clean = [(a, r2(d), r2(c)) for a, d, c in lines if r2(d) != 0 or r2(c) != 0]
    assert sum(l[1] for l in clean) == sum(l[2] for l in clean), (events[-1], clean)
    if not clean:
        return None
    e = {'event': len(events) - 1, 'date': day, 'branch': branch, 'lines': clean, 'opening': opening, 'closing': closing}
    entries.append(e)
    expect[-1].append(OrderedDict(date=day, branch=branch, lines=[[a, float(d), float(c)] for a, d, c in clean]))
    return e


def undo(e, day=None):
    """BR D-1: the opposite entry, dated the day of the correction, in the same branch."""
    return post(day or today(), e['branch'], [(a, c, d) for a, d, c in e['lines']], opening=e['opening'], closing=e['closing'])


def net(account, upto=None, frm=None, branch=None, **no):
    """Debits minus credits. no: skip_opening, skip_closing."""
    t = Decimal(0)
    for e in entries:
        if upto and e['date'] > upto or frm and e['date'] < frm or branch and e['branch'] != branch:
            continue
        if no.get('skip_opening') and e['opening'] or no.get('skip_closing') and e['closing']:
            continue
        t += sum(d - c for a, d, c in e['lines'] if a == account)
    return t


def accounts():
    return sorted({l[0] for e in entries for l in e['lines']})


# ── what the clinic sells ────────────────────────────────────────────────

services = {
    'consult': ('cons', 500, False), 'dressing': ('proc', '99.99', False), 'laser': ('derm', 1000, True), 'filling': ('dent', 750, False),
    'implant': ('dent', 5000, False), 'cleaning': ('dent', 350, False), 'cbc': ('lab', 180, False), 'xray': ('rad', 350, False),
}
contracts = {     # co-pay, contract prices, not covered
    'mednet': (20, {'consult': 450}, ['xray']),
    'nile': (10, {'consult': 505}, []),
}
TERMS = {'mednet': 30, 'nile': 15}
packages = {'laser3': ('laser', 3, 1000), 'clean4': ('cleaning', 4, 1200)}

patients = OrderedDict()   # name → insurer
invoices = OrderedDict()
credit = defaultdict(Decimal)      # CSH: what the clinic holds for a patient
payments = OrderedDict()
receipts = []
shifts = OrderedDict()
packs = OrderedDict()
claims = OrderedDict()
bills = OrderedDict()
expenses = OrderedDict()
assets = OrderedDict()
loans = OrderedDict()
statements = []            # commission statements
notes = []                 # credit notes
tax_paid = []
doctor_paid = []


def work_out(inv):
    """INV "What the invoice works out"."""
    lines = inv['lines']
    sub = r2(sum(l['amount'] for l in lines))
    disc = r2(sub * D(inv['discount']) / 100)
    left, vat, covered, covered_vat = disc, Decimal(0), Decimal(0), Decimal(0)
    for i, l in enumerate(lines):
        l['discount'] = left if i == len(lines) - 1 else r2(disc * l['amount'] / sub)      # INV 2: shared in proportion
        left -= l['discount']
        l['net'] = l['amount'] - l['discount']
        l['vat'] = r2(l['net'] * VAT / 100) if l['taxable'] else Decimal(0)                # INV 3: on what is left
        vat += l['vat']
        if l['covered']:
            covered += l['net'] + l['vat']
            covered_vat += l['vat']
    total = sub - disc + vat
    inv.update(subtotal=sub, discount_amount=disc, vat=vat, total=total, patient=total, insurer=Decimal(0), wht=Decimal(0))
    if inv['insurer_name']:
        copay = pound(covered * D(contracts[inv['insurer_name']][0]) / 100)                # INV 5
        inv['patient'] = copay + (total - covered)
        inv['insurer'] = total - inv['patient']
        share_vat = r2(inv['insurer'] * covered_vat / covered)                             # INV 6: without its VAT
        inv['wht'] = r2((inv['insurer'] - share_vat) * WHT / 100)
    return inv


def line_of(service, qty, insurer):
    cat, price, taxable = services[service]
    ok = True
    if insurer:
        price = contracts[insurer][1].get(service, price)                                  # INV 1: the contract price
        ok = service not in contracts[insurer][2]
    return {'service': service, 'category': cat, 'qty': qty, 'price': D(price), 'amount': r2(D(price) * qty), 'taxable': taxable, 'covered': ok}


def invoice_entry(inv):
    """INV "The accounting entry"; PKG: a package is held as unearned (2300)."""
    out = [('1100', inv['patient'], 0), ('1110', inv['insurer'], 0), (DISCOUNTS, inv['discount_amount'], 0)]
    by = defaultdict(Decimal)
    for l in inv['lines']:
        by['2300' if l.get('package') else REVENUE[l['category']]] += l['amount']
    return out + [(a, 0, v) for a, v in sorted(by.items())] + [('2100', 0, inv['vat'])]


def patient(name, insurer=None):
    patients[name] = insurer
    ev(now['at'], 'owner', 'patient', key=name, insurer=insurer)


def invoice(at, who, key, who_for, branch, lines, doctor=None, discount=0, approve=None, currency=None, rate=None, issue=True):
    ins = patients[who_for]
    ev(at, who, 'draft', key=key, patient=who_for, doctor=doctor, lines=[[s, q] for s, q in lines], discount=discount, currency=currency, rate=rate)
    inv = {'patient_name': who_for, 'insurer_name': ins, 'branch': branch, 'date': at[:10], 'doctor': doctor, 'discount': discount, 'currency': currency or 'EGP',
           'rate': D(rate or 1), 'lines': [line_of(s, q, ins) for s, q in lines], 'paid': Decimal(0), 'credited': Decimal(0), 'ins_paid': Decimal(0), 'ins_credited': Decimal(0),
           'ins_off': Decimal(0), 'tax_taken': Decimal(0), 'status': 'draft', 'opening': False, 'claim': None, 'history': []}
    invoices[key] = work_out(inv)
    if approve:
        ev(at, approve, 'approve_discount', key=key)
    if issue:
        issue_it(at, who, key)
    return inv


def issue_it(at, who, key):
    inv = invoices[key]
    ev(at, who, 'issue', key=key)
    inv['status'] = 'issued'
    inv['entry'] = post(inv['date'], inv['branch'], invoice_entry(inv))
    for l in inv['lines']:
        if l.get('package'):
            packs[l['pack']] = {'patient': inv['patient_name'], 'invoice': key, 'line': l, 'given': 0, 'total': l['sessions'], 'value': l['amount'], 'earned': Decimal(0),
                                'status': 'active', 'branch': inv['branch'], 'category': l['category'], 'sold': today(), 'sessions': []}


def due(inv):
    return inv['patient'] - inv['paid'] - inv['credited']


def ins_due(inv):
    return inv['insurer'] - inv['ins_paid'] - inv['ins_credited'] - inv['ins_off']


def shift(at, who, key, branch, floating):
    ev(at, who, 'open_shift', key=key, float=floating)
    shifts[key] = {'who': who, 'branch': branch, 'float': D(floating), 'in': defaultdict(Decimal), 'out': defaultdict(Decimal), 'open': True, 'date': at[:10]}


def on_shift(who):
    return next(s for s in shifts.values() if s['who'] == who and s['open'])


def receive(who, method, amount, key, kind, patient_name, **more):
    s = on_shift(who)
    s['in' if kind != 'refund' else 'out'][method] += amount
    payments[key] = dict(kind=kind, method=method, amount=amount, patient=patient_name, shift=s, status='posted', date=today(), branch=s['branch'], **more)
    return s['branch']


def collect(at, who, key, inv_key, method=None, amount=0, use_credit=0, currency=None, rate=None):
    """CSH "Payments": a receipt clears the receivable; foreign money at the invoice's rate, the difference is an exchange gain or loss."""
    inv = invoices[inv_key]
    ev(at, who, 'collect', key=key, invoice=inv_key, method=method, amount=amount, credit=use_credit, currency=currency, rate=rate)
    if use_credit:
        c = D(use_credit)
        assert c <= credit[inv['patient_name']] and c <= due(inv)
        post(today(), inv['branch'], [('2300', c, 0), ('1100', 0, c)])                      # CSH: used on an invoice, no money moves
        inv['paid'] += c
        credit[inv['patient_name']] -= c
        payments[key + '/credit'] = dict(kind='credit', method='credit', amount=c, cleared=c, fx=Decimal(0), patient=inv['patient_name'], status='posted', date=today(), branch=inv['branch'], shift=None, invoice=inv_key)
    if amount:
        received = r2(D(amount) * D(rate or 1))
        cleared = r2(D(amount) * inv['rate']) if currency and currency == inv['currency'] else received
        assert cleared <= due(inv), (inv_key, cleared, due(inv))
        fx = received - cleared
        branch = receive(who, method, received, key, 'payment', inv['patient_name'], invoice=inv_key, cleared=cleared, fx=fx)
        payments[key]['entry'] = post(today(), branch, [(money(method), received, 0), ('5930', max(-fx, 0), 0), ('1100', 0, cleared), ('4100', 0, max(fx, 0))])
        inv['paid'] += cleared


def advance(at, who, key, name, method, amount):
    ev(at, who, 'advance', key=key, patient=name, method=method, amount=amount)
    branch = receive(who, method, D(amount), key, 'advance', name, invoice=None, cleared=D(amount), fx=Decimal(0))
    payments[key]['entry'] = post(today(), branch, [(money(method), amount, 0), ('2300', 0, amount)])
    credit[name] += D(amount)


def give_back(at, who, key, name, method, amount):
    ev(at, who, 'refund_credit', key=key, patient=name, method=method, amount=amount)
    branch = receive(who, method, D(amount), key, 'refund', name, invoice=None, cleared=D(amount), fx=Decimal(0))
    post(today(), branch, [('2300', amount, 0), (money(method), 0, amount)])
    credit[name] -= D(amount)
    assert credit[name] >= 0


def void_receipt(at, who, key):
    ev(at, who, 'void_receipt', key=key)
    p = payments[key]
    p['status'] = 'voided'
    p['shift']['in'][p['method']] -= p['amount']
    undo(p['entry'])
    if p['invoice']:
        invoices[p['invoice']]['paid'] -= p['cleared']
    else:
        credit[p['patient']] -= p['amount']


def credit_note(at, who, key, inv_key, take, settlement=None):
    """CSH "Credit notes" and CLM "Correcting an insured invoice". take: (line, quantity)."""
    inv = invoices[inv_key]
    ev(at, who, 'credit_note', key=key, invoice=inv_key, lines=[[i, q] for i, q in take], settlement=settlement)
    amount = disc = vat = Decimal(0)
    rev = defaultdict(Decimal)
    for i, q in take:
        l = inv['lines'][i]
        part = D(q) / l['qty']                                                             # CSH: the same share of the amount, the discount and the VAT
        a, d, v = r2(l['amount'] * part), r2(l['discount'] * part), r2(l['vat'] * part)
        l['back'] = l.get('back', 0) + q
        amount, disc, vat = amount + a, disc + d, vat + v
        rev[REVENUE[l['category']]] += a
    total = amount - disc + vat
    if inv['insurer_name']:
        left = {'insurer_name': inv['insurer_name'], 'discount': 0, 'lines': [
            {**l, 'amount': r2(l['amount'] * (l['qty'] - l.get('back', 0)) / l['qty'])} for l in inv['lines'] if l['qty'] > l.get('back', 0)]}
        work_out(left)                                                                     # CLM: what is left is split again
        for_patient = inv['patient'] - inv['credited'] - left['patient']
        for_insurer = total - for_patient
        inv['wht'] = left['wht']
    else:
        for_patient, for_insurer = total, Decimal(0)
    lines = [(a, v, 0) for a, v in sorted(rev.items())] + [('2100', vat, 0), (DISCOUNTS, 0, disc), ('1100', 0, for_patient), ('1110', 0, for_insurer)]
    post(today(), inv['branch'], lines)
    inv['credited'] += for_patient
    inv['ins_credited'] += for_insurer
    over = max(-due(inv), Decimal(0))
    if over:                                                                               # CSH: he had paid more than he now owes
        inv['paid'] -= over
        if settlement == 'credit':
            post(today(), inv['branch'], [('1100', over, 0), ('2300', 0, over)])
            credit[inv['patient_name']] += over
        else:
            method = 'cash' if settlement == 'cash' else 'transfer'
            branch = receive(who, method, over, key + '/refund', 'refund', inv['patient_name'], invoice=inv_key, cleared=over, fx=Decimal(0))
            post(today(), branch, [('1100', over, 0), (money(method), 0, over)])
    notes.append({'key': key, 'invoice': inv_key, 'date': today(), 'base': amount - disc, 'vat': vat, 'total': total, 'patient': for_patient, 'insurer': for_insurer, 'refund': over, 'branch': inv['branch'], 'rev': dict(rev), 'disc': disc})


def close_shift(at, who, key, difference=0):
    """BR "Cash over/short": expected = float + cash in − cash out; a shortage debits 5910, an overage credits it."""
    s = shifts[key]
    s['expected'] = s['float'] + s['in']['cash'] - s['out']['cash']
    s['counted'] = s['expected'] + D(difference)
    s['variance'] = D(difference)
    ev(at, who, 'close_shift', key=key, counted=float(s['counted']))
    s['open'] = False
    s['closed'] = today()
    v = D(difference)
    if v < 0:
        post(today(), s['branch'], [('5910', -v, 0), ('1000', 0, -v)])
    elif v > 0:
        post(today(), s['branch'], [('1000', v, 0), ('5910', 0, v)])


# ── packages (PKG) ───────────────────────────────────────────────────────

def sell_package(at, who, key, inv_key, who_for, pack, branch, discount=0, approve=None):
    service, sessions, price = packages[pack]
    ev(at, who, 'sell_package', key=inv_key, patient=who_for, package=pack)
    cat, _, taxable = services[service]
    line = {'service': service, 'category': cat, 'qty': 1, 'price': D(price), 'amount': r2(price), 'taxable': taxable, 'covered': False, 'package': pack, 'pack': key, 'sessions': sessions}
    invoices[inv_key] = work_out({'patient_name': who_for, 'insurer_name': None, 'branch': branch, 'date': at[:10], 'doctor': None, 'discount': discount, 'currency': 'EGP', 'rate': D(1), 'lines': [line],
                                  'paid': Decimal(0), 'credited': Decimal(0), 'ins_paid': Decimal(0), 'ins_credited': Decimal(0), 'ins_off': Decimal(0), 'tax_taken': Decimal(0),
                                  'status': 'draft', 'opening': False, 'claim': None, 'history': []})
    if discount:
        ev(at, who, 'set_discount', key=inv_key, package=pack, discount=discount)
    if approve:
        ev(at, approve, 'approve_discount', key=inv_key)
    issue_it(at, who, inv_key)


def session(at, who, pack):
    ev(at, who, 'session', package=pack)
    p = packs[pack]
    p['given'] += 1
    upto = r2(p['value'] * p['given'] / p['total'])                                        # PKG: 333.33 + 333.34 + 333.33
    share = upto - p['earned']
    p['earned'] = upto
    p['sessions'].append((share, post(today(), p['branch'], [('2300', share, 0), (REVENUE[p['category']], 0, share)])))
    if p['given'] == p['total']:
        p['status'] = 'completed'


def void_session(at, who, pack):
    ev(at, who, 'void_session', package=pack)
    p = packs[pack]
    share, e = p['sessions'].pop()
    p['given'] -= 1
    p['earned'] -= share
    undo(e)


def cancel_package(at, who, pack):
    """PKG: the unused value, less its share of the discount, plus its share of the VAT goes back to him as credit."""
    ev(at, who, 'cancel_package', package=pack)
    p = packs[pack]
    l = p['line']
    unused = p['value'] - p['earned']
    disc = l['discount'] - r2(l['discount'] * p['given'] / p['total'])
    vat = l['vat'] - r2(l['vat'] * p['given'] / p['total'])
    p['released'] = unused - disc + vat
    p['status'] = 'cancelled'
    p['vat_back'] = vat
    p['closed'] = today()
    # the unearned part and his new credit are both 2300, so only the difference between them shows
    post(today(), p['branch'], [('2300', max(unused - p['released'], 0), 0), ('2100', vat, 0), (DISCOUNTS, 0, disc), ('2300', 0, max(p['released'] - unused, 0))])
    credit[p['patient']] += p['released']


def expire_package(at, who, pack):
    ev(at, who, 'expire_package', package=pack)
    p = packs[pack]
    left = p['value'] - p['earned']
    p['earned'] = p['value']
    p['status'] = 'expired'
    post(today(), p['branch'], [('2300', left, 0), (REVENUE[p['category']], 0, left)])


# ── claims (CLM) ─────────────────────────────────────────────────────────

def claim(at, who, key, insurer, keys):
    ev(at, who, 'claim', key=key, insurer=insurer, invoices=keys)
    claims[key] = {'insurer': insurer, 'date': at[:10], 'status': 'submitted', 'lines': OrderedDict((k, {'claimed': ins_due(invoices[k]), 'approved': None, 'paid': Decimal(0), 'off': Decimal(0)}) for k in keys), 'payments': OrderedDict()}
    for k in keys:
        invoices[k]['claim'] = key


def answer(at, who, key, approved):
    ev(at, who, 'answer', key=key, approved=approved)
    c = claims[key]
    for k, v in approved.items():
        c['lines'][k]['approved'] = D(v)
    c['status'] = 'approved'


def claim_pay(at, who, key, pay_key, gross, withheld=None):
    """CLM: a part payment goes to the first invoice first; the tax follows it in proportion and adds up exactly. Posted without a branch."""
    ev(at, who, 'claim_pay', key=key, payment=pay_key, gross=gross, withheld=withheld)
    c = claims[key]
    left, rows = D(gross), []
    for k, l in c['lines'].items():
        part = min(left, l['approved'] - l['paid'] - l.get('short', 0))
        if part <= 0:
            continue
        inv = invoices[k]
        already = inv['ins_paid']
        tax = r2(inv['wht'] * (already + part) / (inv['insurer'] - inv['ins_credited'])) - inv['tax_taken']
        rows.append([k, part, tax])
        left -= part
    assert left == 0, (key, left)
    if withheld is not None:
        assert len(rows) == 1
        rows[0][2] = D(withheld)                                                           # CLM: type what the insurer's statement shows
    for k, part, tax in rows:
        c['lines'][k]['paid'] += part
        invoices[k]['ins_paid'] += part
        invoices[k]['tax_taken'] += tax
    tax = sum(r[2] for r in rows)
    e = post(today(), None, [('1010', D(gross) - tax, 0), ('1160', tax, 0), ('1110', 0, gross)])
    c['payments'][pay_key] = {'rows': rows, 'entry': e, 'gross': D(gross), 'tax': tax, 'date': today(), 'status': 'posted'}


def claim_void(at, who, key, pay_key):
    ev(at, who, 'claim_void', key=key, payment=pay_key)
    p = claims[key]['payments'][pay_key]
    p['status'] = 'voided'
    undo(p['entry'])
    for k, part, tax in p['rows']:
        claims[key]['lines'][k]['paid'] -= part
        invoices[k]['ins_paid'] -= part
        invoices[k]['tax_taken'] -= tax


def write_off(at, who, key, inv_key, amount):
    ev(at, who, 'write_off', key=key, invoice=inv_key, amount=amount)
    claims[key]['lines'][inv_key]['off'] += D(amount)
    invoices[inv_key]['ins_off'] += D(amount)
    post(today(), invoices[inv_key]['branch'], [('5920', amount, 0), ('1110', 0, amount)])   # the loss is of the branch that made the sale


# ── money out (EXP) ──────────────────────────────────────────────────────

def expense(at, who, key, category, account, amount, branch, paid_from, vat=False, short=None):
    """short: the closed shift that is short by it. EXP "Which drawer paid": cash went out with the count, so 5910 goes down and not cash."""
    ev(at, who, 'expense', key=key, category=category, net=amount, branch=branch, paid_from=paid_from, vat=vat, **({'shift': short} if short else {}))
    v = r2(D(amount) * VAT / 100) if vat else Decimal(0)
    e = post(today(), branch, [(account, amount, 0), ('1150', v, 0), ('5910' if short else '1000' if paid_from == 'cash' else '1010', 0, D(amount) + v)])
    expenses[key] = {'entry': e, 'net': D(amount), 'vat': v, 'status': 'posted', 'date': today(), 'account': account, 'branch': branch}


def shared_expense(at, who, key, category, account, amount, cash_of):
    """EXP: a cost of the whole clinic belongs to no branch, and the cash still leaves one. What is between the two passes through 2000."""
    ev(at, who, 'expense', key=key, category=category, net=amount, branch=None, cash_branch=cash_of, paid_from='cash', vat=False)
    cost = post(today(), None, [(account, amount, 0), ('2000', 0, amount)])
    paid = post(today(), cash_of, [('2000', amount, 0), ('1000', 0, amount)])
    expenses[key] = {'entry': cost, 'paid': paid, 'net': D(amount), 'vat': Decimal(0), 'status': 'posted', 'date': today(), 'account': account, 'branch': None}


def void_expense(at, who, key, returned=False):
    """returned: EXP "Corrections": the money of a closed drawer came back to the safe, so cash goes up and nothing is short any more."""
    ev(at, who, 'void_expense', key=key, **({'money': 'returned'} if returned else {}))
    x = expenses[key]
    x['status'] = 'voided'
    undo(x['entry'])
    if 'paid' in x:
        undo(x['paid'])
    if returned:
        post(today(), x['branch'], [('1000', x['net'] + x['vat'], 0), ('5910', 0, x['net'] + x['vat'])])


def bill(at, who, key, supplier, branch, lines, due_date, vat, wht):
    ev(at, who, 'bill', key=key, supplier=supplier, branch=branch, lines=[[c, a] for c, _, a in lines], due=due_date, vat=vat, wht=wht)
    base = sum(D(a) for _, _, a in lines)
    v = r2(base * VAT / 100) if vat else Decimal(0)
    w = r2(base * WHT / 100) if wht else Decimal(0)
    owed = base + v - w
    e = post(today(), branch, [(acc, a, 0) for _, acc, a in lines] + [('1150', v, 0), ('2150', 0, w), ('2000', 0, owed)])
    bills[key] = {'supplier': supplier, 'owed': owed, 'paid': Decimal(0), 'plan': [(due_date, owed)], 'status': 'posted', 'entry': e, 'vat': v, 'wht': w, 'date': today(), 'branch': branch, 'pays': {}}


def pay_bill(at, who, key, pay_key, amount, paid_from):
    """EXP: a payment belongs to the branch of the bill, whoever pays it. A bill the clinic brought with it has none: the first branch pays it."""
    ev(at, who, 'pay_bill', key=key, payment=pay_key, amount=amount, paid_from=paid_from)
    b = bills[key]
    b['paid'] += D(amount)
    assert b['paid'] <= b['owed']
    b['pays'][pay_key] = (D(amount), post(today(), b['branch'] or A, [('2000', amount, 0), ('1000' if paid_from == 'cash' else '1010', 0, amount)]))


def void_bill_payment(at, who, key, pay_key):
    ev(at, who, 'void_bill_payment', key=key, payment=pay_key)
    amount, e = bills[key]['pays'].pop(pay_key)
    bills[key]['paid'] -= amount
    undo(e)


def cancel_bill(at, who, key):
    ev(at, who, 'cancel_bill', key=key)
    bills[key]['status'] = 'cancelled'
    undo(bills[key]['entry'])


def pay_tax(at, who, key, kind, amount, paid_from, cash_of=A):
    """TAX "Paying the tax office": the cash leaves the branch that is chosen."""
    ev(at, who, 'pay_tax', key=key, kind=kind, amount=amount, paid_from=paid_from, cash_branch=cash_of)
    e = post(today(), cash_of, [('2100' if kind == 'vat' else '2150', amount, 0), ('1000' if paid_from == 'cash' else '1010', 0, amount)])
    tax_paid.append({'key': key, 'kind': kind, 'amount': D(amount), 'entry': e, 'status': 'posted', 'date': today()})


def void_tax(at, who, key):
    ev(at, who, 'void_tax', key=key)
    p = next(p for p in tax_paid if p['key'] == key)
    p['status'] = 'voided'
    undo(p['entry'])


MOVES = {     # EXP "Cash and bank": the account that goes up (or the debt that goes down), and the one the money leaves
    'to_bank': lambda place: ('1010', '1000'), 'owner_out': lambda place: ('3200', place), 'insurance': lambda place: ('2210', place),
}
movements = OrderedDict()


def movement(at, who, key, kind, amount, branch, place):
    ev(at, who, 'move_money', key=key, kind=kind, amount=amount, branch=branch, place=place)
    up, down = MOVES[kind]('1000' if place == 'cash' else '1010')
    movements[key] = post(today(), branch, [(up, amount, 0), (down, 0, amount)])


def void_movement(at, who, key):
    ev(at, who, 'void_movement', key=key)
    undo(movements[key])


# ── equipment (FA) ───────────────────────────────────────────────────────

COST = {'medical': '1300', 'furniture': '1310'}


def asset(at, who, key, branch, category, cost, years, source, salvage=0, accumulated=0, start=None, funding='paid', paid_from=None, down=0, supplier=None, plan=None, lender=None, rows=None):
    ev(at, who, 'asset', key=key, branch=branch, category=category, cost=cost, years=years, source=source, salvage=salvage, accumulated=accumulated, start=start, funding=funding, paid_from=paid_from,
       down=down, supplier=supplier, plan=plan, lender=lender, rows=rows)
    months = int((D(years) * 12).quantize(Decimal(1), ROUND_HALF_UP))
    a = {'branch': branch, 'category': category, 'cost': D(cost), 'months': months, 'salvage': D(salvage), 'before': D(accumulated), 'worn': Decimal(0), 'charged': 0, 'start': start or '2036-01', 'status': 'active', 'code': key}
    assets[key] = a
    if source == 'opening':
        return                                                                             # FA: nothing is recorded, it is in the opening balances
    paid = D(cost) if funding == 'paid' else D(down)
    out = {'cash': '1000', 'bank': '1010', 'owner': '3100', None: '1010'}[paid_from]
    rest = D(cost) - paid
    a['entry'] = post(today(), branch or A, [(COST[category], cost, 0), (out, 0, paid), ('2000' if funding == 'credit' else '2500', 0, rest)])
    if funding == 'credit':
        parts = [(d, r2(rest * D(v) / 100) if mode == 'percent' else D(v)) for mode, v, d in plan]
        assert sum(p[1] for p in parts) == rest
        bills[key] = {'supplier': supplier, 'owed': rest, 'paid': Decimal(0), 'plan': parts, 'status': 'posted', 'entry': None, 'vat': Decimal(0), 'wht': Decimal(0), 'date': today(), 'branch': branch, 'pays': {}}
    if funding == 'loan':
        assert sum(D(p) for _, p, _ in rows) == rest
        loans[key] = {'lender': lender, 'rows': [{'due': d, 'principal': D(p), 'interest': D(i), 'paid': None} for d, p, i in rows], 'branch': branch or A, 'shared': branch is None, 'principal': rest}


def remove_asset(at, who, key):
    ev(at, who, 'remove_asset', key=key)
    assets[key]['status'] = 'cancelled'
    undo(assets[key]['entry'])


def repay_loan(at, who, key, n, paid_from):
    ev(at, who, 'repay_loan', key=key, row=n, paid_from=paid_from)
    row = loans[key]['rows'][n]
    shared = loans[key]['shared']                                                          # FA: the interest of a shared asset is a cost of no branch, through 2000
    row['cost'] = post(today(), None, [('5370', row['interest'], 0), ('2000', 0, row['interest'])]) if shared else None
    row['paid'] = post(today(), loans[key]['branch'], [('2500', row['principal'], 0), ('2000' if shared else '5370', row['interest'], 0), ('1000' if paid_from == 'cash' else '1010', 0, row['principal'] + row['interest'])])


def void_repayment(at, who, key, n):
    ev(at, who, 'void_repayment', key=key, row=n)
    if loans[key]['rows'][n]['cost']:
        undo(loans[key]['rows'][n]['cost'])
    undo(loans[key]['rows'][n]['paid'])
    loans[key]['rows'][n]['paid'] = None


def dispose(at, who, key, method, proceeds=0, to=None):
    """FA "Selling or scrapping": nothing is charged for the month of the sale."""
    ev(at, who, 'dispose', key=key, method=method, proceeds=proceeds, to=to)
    a = assets[key]
    worn = a['before'] + a['worn']
    result = D(proceeds) - (a['cost'] - worn)
    a['status'] = 'disposed'
    a['proceeds'], a['result'], a['sold_on'] = D(proceeds), result, today()
    apart = a['branch'] is None and to == 'cash'                                            # FA: a shared asset: the cash is of the branch that got it, the loss of none
    if apart:
        post(today(), A, [('1000', proceeds, 0), ('2000', 0, proceeds)])
    post(today(), a['branch'], [('1390', worn, 0), ('2000' if apart else '1000' if to == 'cash' else '1010', proceeds, 0), ('5940', max(-result, 0), 0), (COST[a['category']], 0, a['cost']), ('4110', 0, max(result, 0))])


depreciation = []


def month_after(m):
    y, n = int(m[:4]), int(m[5:])
    return f'{y + n // 12}-{n % 12 + 1:02d}'


def depreciate(at, who, upto):
    """FA: straight line, full months, one entry per branch, dated the last day of the month (or today)."""
    ev(at, who, 'depreciate', month=upto)
    by, rows = defaultdict(Decimal), []
    for a in assets.values():
        if a['status'] != 'active' or a['start'] > upto:
            continue
        n, m = a['charged'], a['start']
        for _ in range(n):
            m = month_after(m)
        while m <= upto and n < a['months']:
            whole = a['cost'] - a['salvage'] - a['before']
            each = r2(whole / a['months'])
            part = whole - each * (a['months'] - 1) if n == a['months'] - 1 else each
            by[a['branch']] += part
            rows.append((a, part))
            n += 1
            m = month_after(m)
    done = [post(today(), b, [('5400', v, 0), ('1390', 0, v)]) for b, v in sorted(by.items(), key=lambda x: [A, B].index(x[0]))]
    for a, part in rows:
        a['worn'] += part
        a['charged'] += 1
    depreciation.append({'entries': done, 'rows': rows, 'total': sum(by.values())})


def cancel_depreciation(at, who):
    ev(at, who, 'cancel_depreciation')
    run = depreciation.pop()
    for e in run['entries']:
        undo(e)
    for a, part in run['rows']:
        a['worn'] -= part
        a['charged'] -= 1


# ── doctors (COM) ────────────────────────────────────────────────────────

terms = {     # percent of what is collected for these kinds of service, and a fixed fee instead for some services
    'layla': (40, ['cons', 'proc', 'dent', 'derm'], {}, A),
    'sami': (30, ['cons', 'proc', 'dent', 'derm'], {'filling': 100}, B),
}
earned = defaultdict(lambda: defaultdict(Decimal))
owed_doctor = defaultdict(Decimal)


def commission_of(inv):
    """COM "What counts": the fee after discount and before VAT, in the part that was really collected. A fixed fee replaces the percentage."""
    percent, kinds, fees, _ = terms[inv['doctor']]
    whole = inv['total'] - inv['credited'] - inv['ins_credited']
    got = inv['paid'] + inv['ins_paid']
    base = fixed = Decimal(0)
    for l in inv['lines']:
        left = l['qty'] - l.get('back', 0)
        if l['service'] in fees:
            fixed += D(fees[l['service']]) * left
        elif l['category'] in kinds:
            base += l['net'] * left / l['qty']
    if whole <= 0:
        return Decimal(0)
    return r2(r2(base * got / whole) * percent / 100) + r2(fixed * got / whole)


def run_commissions(at, who, only=None):
    ev(at, who, 'run_commissions', doctor=only)
    for doc in ([only] if only else list(terms)):
        rows = {}
        for k, inv in invoices.items():
            if inv['doctor'] != doc or inv['status'] == 'draft':
                continue
            total = commission_of(inv) if inv['status'] == 'issued' else Decimal(0)
            if total != earned[doc][k]:
                rows[k] = total - earned[doc][k]
        if not rows:
            continue
        total = sum(rows.values())
        for k, v in rows.items():
            earned[doc][k] += v
        owed_doctor[doc] += total
        e = post(today(), terms[doc][3], [('5100', max(total, 0), 0), ('2010', max(-total, 0), 0), ('5100', 0, max(-total, 0)), ('2010', 0, max(total, 0))])
        statements.append({'doctor': doc, 'rows': rows, 'total': total, 'entry': e, 'date': today(), 'status': 'accrued'})


def cancel_commission(at, who, doc):
    ev(at, who, 'cancel_commission', doctor=doc)
    s = [s for s in statements if s['doctor'] == doc and s['status'] == 'accrued'][-1]
    s['status'] = 'cancelled'
    for k, v in s['rows'].items():
        earned[doc][k] -= v
    owed_doctor[doc] -= s['total']
    undo(s['entry'])


def pay_doctor(at, who, key, doc, amount, paid_from):
    ev(at, who, 'pay_doctor', key=key, doctor=doc, amount=amount, paid_from=paid_from)
    owed_doctor[doc] -= D(amount)
    assert owed_doctor[doc] >= 0
    doctor_paid.append({'key': key, 'doctor': doc, 'amount': D(amount), 'status': 'posted', 'entry': post(today(), terms[doc][3], [('2010', amount, 0), ('1000' if paid_from == 'cash' else '1010', 0, amount)])})


def receive_doctor(at, who, key, doc, amount, into, cash_of):
    """COM "The steps", 4: what he gives back. No income: what he owes goes down. Cash goes into the branch that is chosen."""
    ev(at, who, 'receive_doctor', key=key, doctor=doc, amount=amount, received_in=into, cash_branch=cash_of)
    owed_doctor[doc] += D(amount)
    assert owed_doctor[doc] <= 0
    doctor_paid.append({'key': key, 'doctor': doc, 'amount': -D(amount), 'status': 'posted', 'entry': post(today(), cash_of if into == 'cash' else terms[doc][3], [('1000' if into == 'cash' else '1010', amount, 0), ('2010', 0, amount)])})


def void_doctor(at, who, key):
    ev(at, who, 'void_doctor', key=key)
    p = next(p for p in doctor_paid if p['key'] == key)
    p['status'] = 'voided'
    owed_doctor[p['doctor']] += p['amount']
    undo(p['entry'])


# ── salaries (PAY) ───────────────────────────────────────────────────────

rules = {'employee_percent': 11, 'employer_percent': '18.75', 'divisor': 30, 'hours_per_day': 8, 'overtime_multiplier': '1.5'}
staff = OrderedDict()
payroll = {}


def employee(at, key, branch, basic, joined, allowance=0, deduction=0, insured=None, tax=0):
    ev(at, 'hr', 'employee', key=key, branch=branch, basic=basic, joined=joined, allowance=allowance, deduction=deduction, insured=insured, tax=tax)
    staff[key] = {'branch': branch, 'basic': D(basic), 'joined': joined, 'allowance': D(allowance), 'deduction': D(deduction), 'insured': insured, 'tax': D(tax), 'absent': 0, 'overtime': D(0)}


def attendance(at, key, day, absent=False, overtime=0):
    ev(at, 'hr', 'attendance', key=key, day=day, absent=absent, overtime=overtime)
    staff[key]['absent'] += 1 if absent else 0
    staff[key]['overtime'] += D(overtime)


def pay_of(e, bonus):
    """PAY "How the pay is worked out": every figure rounded to the cent where it is worked out."""
    days = 31 if e['joined'] < '2035-12-01' else 31 - int(e['joined'][8:]) + 1
    basic = r2(e['basic'] * days / 31)
    day = e['basic'] / rules['divisor']
    absence = min(r2(day * e['absent']), basic)
    overtime = r2(day / rules['hours_per_day'] * D(rules['overtime_multiplier']) * e['overtime'])
    earnings = basic + e['allowance'] + overtime + D(bonus) - absence
    ins = D(e['insured'] or 0)
    mine, theirs = r2(ins * rules['employee_percent'] / 100), r2(ins * D(rules['employer_percent']) / 100)
    return {'earnings': earnings, 'mine': mine, 'theirs': theirs, 'tax': e['tax'], 'held': e['deduction'], 'net': earnings - mine - e['tax'] - e['deduction'], 'overtime': overtime, 'absence': absence, 'basic': basic}


def payroll_post(at, bonuses, prepare=True):
    if prepare:
        ev(at, 'hr', 'payroll_prepare', month='2035-12')
        for k, v in bonuses.items():
            ev(at, 'hr', 'payroll_bonus', key=k, bonus=v)
    ev(at, 'accountant', 'payroll_post')
    payroll['lines'] = {k: {**pay_of(e, bonuses.get(k, 0)), 'branch': e['branch'], 'paid': Decimal(0)} for k, e in staff.items()}
    payroll['entries'] = []
    for b in (A, B):
        t = defaultdict(Decimal)
        for l in payroll['lines'].values():
            if l['branch'] == b:
                for f in ('earnings', 'mine', 'theirs', 'tax', 'held', 'net'):
                    t[f] += l[f]
        payroll['entries'].append(post(today(), b, [('5200', t['earnings'], 0), ('5210', t['theirs'], 0), ('2200', 0, t['net']), ('2210', 0, t['mine'] + t['theirs']), ('2220', 0, t['tax']), ('2230', 0, t['held'])]))


def payroll_cancel(at):
    ev(at, 'accountant', 'payroll_cancel')
    for e in payroll['entries']:
        undo(e)


def payroll_pay(at, key, who_for, paid_from):
    ev(at, 'accountant', 'payroll_pay', key=key, employees=who_for, paid_from=paid_from)
    payroll[key] = []
    for b in (A, B):
        some = [l for k, l in payroll['lines'].items() if k in who_for and l['branch'] == b]
        if not some:
            continue
        amount = sum(l['net'] for l in some)
        for l in some:
            l['paid'] = l['net']
        payroll[key].append((some, post(today(), b, [('2200', amount, 0), ('1000' if paid_from == 'cash' else '1010', 0, amount)])))


def payroll_void(at, key):
    ev(at, 'accountant', 'payroll_void', key=key)
    for some, e in payroll[key]:
        undo(e)
        for l in some:
            l['paid'] = Decimal(0)


# ── opening balances (OB) ────────────────────────────────────────────────

def opening(at, who, key, **d):
    ev(at, who, 'opening', key=key, **d)
    out = []
    for b, v in d['cash'].items():
        out.append(post(today(), b, [('1000', v, 0), ('3000', 0, v)], opening=True))
    lines = [('1010', d['bank'], 0), ('1200', d['stock'], 0)]
    eq = D(d['bank']) + D(d['stock'])
    for _, cat, cost, worn in d['equipment']:
        lines += [(COST[cat], cost, 0), ('1390', 0, worn)]
        eq += D(cost) - D(worn)
    for side, acc, sign in (('owing', '1100', 1), ('insurers', '1110', 1), ('advances', '2300', -1), ('suppliers', '2000', -1)):
        for _, v in d[side].items():
            lines.append((acc, v, 0) if sign > 0 else (acc, 0, v))
            eq += D(v) * sign
    out.append(post(today(), None, lines + [('3000', max(-eq, 0), max(eq, 0))], opening=True))
    return out, eq + sum(D(v) for v in d['cash'].values())


exec_shots = OrderedDict()


# ── what the screens must show ───────────────────────────────────────────

def f(v):
    return float(r2(v))


def signed(code, v):
    """A reader sees what we own and spend as debits, what we owe, own capital and earn as credits."""
    return v if code[0] in '15' or code == DISCOUNTS else -v


def income(frm, to, branch=None):
    """STM "Profit & loss"; the year-end entry and the opening are left out."""
    got = {c: signed(c, net(c, to, frm, branch, skip_opening=True, skip_closing=True)) for c in accounts() if c[0] in '45'}
    got = {c: v for c, v in got.items() if v != 0}
    pick = lambda test: OrderedDict((c, f(v)) for c, v in sorted(got.items()) if test(c))
    rev = pick(lambda c: c[0] == '4' and c != DISCOUNTS and c not in OTHER_INCOME)
    disc = pick(lambda c: c == DISCOUNTS)
    cost = pick(lambda c: c in COST_OF_SERVICES)
    oin = pick(lambda c: c in OTHER_INCOME)
    oout = pick(lambda c: c in OTHER_EXPENSE)
    opex = pick(lambda c: c[0] == '5' and c not in COST_OF_SERVICES and c not in OTHER_EXPENSE)
    t = lambda x: sum((D(v) for v in x.values()), Decimal(0))
    net_rev = t(rev) - t(disc)
    gross = net_rev - t(cost)
    operating = gross - t(opex)
    profit = operating + t(oin) - t(oout)
    return OrderedDict(revenue=rev, discounts=disc, net_revenue=f(net_rev), cost=cost, gross_profit=f(gross), opex=opex, operating_profit=f(operating), other_income=oin, other_expense=oout, net_profit=f(profit))


def balance(day):
    """STM "What we own and owe": both sides agree; the year's profit stands apart until the next year."""
    start = day[:4] + '-01-01'
    b = lambda c: signed(c, sum((d - k for e in entries if e['date'] <= day and not (e['closing'] and e['date'] >= start) for a, d, k in e['lines'] if a == c), Decimal(0)))
    rows = OrderedDict((c, f(b(c))) for c in accounts() if c[0] in '123' and b(c) != 0)
    this = D(income(start, day)['net_profit'])
    before = -sum((net(c, str(int(day[:4]) - 1) + '-12-31') for c in accounts() if c[0] in '45'), Decimal(0))
    own = sum((D(v) for c, v in rows.items() if c[0] == '1'), Decimal(0))
    owe = sum((D(v) for c, v in rows.items() if c[0] == '2'), Decimal(0))
    share = sum((D(v) for c, v in rows.items() if c[0] == '3'), Decimal(0)) + before + this
    assert own == owe + share, (day, own, owe, share)
    if before:
        rows['3900'] = f(D(rows.get('3900', 0)) + before)
    return OrderedDict(lines=rows, assets=f(own), liabilities=f(owe), equity=f(share), profit=f(this))


def cash_of(day, branch=None):
    return net('1000', day, branch=branch) + net('1010', day)


def cash_flow(frm, to):
    """STM "Cash flow": the opening is the starting position, not a movement of cash."""
    before = str(date.fromisoformat(frm) - timedelta(days=1))
    start = lambda c: net(c, before) + sum((d - k for e in entries if e['opening'] and frm <= e['date'] <= to for a, d, k in e['lines'] if a == c), Decimal(0))
    move = {c: -(net(c, to) - start(c)) for c in accounts() if c[0] in '123' and c not in ('1000', '1010', '3900')}
    pl = lambda c: net(c, to, frm, skip_opening=True, skip_closing=True)
    wear, gain, loss = pl('5400'), -pl('4110'), pl('5940')
    sold = sum((a.get('proceeds', Decimal(0)) for a in assets.values() if a['status'] == 'disposed' and frm <= a['sold_on'] <= to), Decimal(0))
    day_to_day = D(income(frm, to)['net_profit']) + sum((v for c, v in move.items() if c[0] == '1' and c not in FIXED or c[0] == '2' and c not in LONG_TERM), Decimal(0)) + wear - gain + loss
    equipment = sum(move.get(c, Decimal(0)) for c in FIXED) - wear + gain - loss
    owners = sum((v for c, v in move.items() if c in LONG_TERM or c[0] == '3'), Decimal(0))
    opening_cash = start('1000') + start('1010')
    change = day_to_day + equipment + owners
    assert opening_cash + change == cash_of(to), (frm, to, opening_cash, change, cash_of(to))
    return OrderedDict(operating=f(day_to_day), sold=f(sold), bought=f(equipment - sold), investing=f(equipment), financing=f(owners), opening_cash=f(opening_cash), net_change=f(change), closing_cash=f(cash_of(to)))


def trial(day):
    """AUD: every account on its own side."""
    out = OrderedDict()
    for c in accounts():
        v = net(c, day)
        if v:
            out[c] = [f(max(v, 0)), f(max(-v, 0))]
    return out


def ledger(frm, to):
    out = OrderedDict()
    before = str(date.fromisoformat(frm) - timedelta(days=1))
    for c in accounts():
        deb = sum((l[1] for e in entries if frm <= e['date'] <= to for l in e['lines'] if l[0] == c), Decimal(0))
        cre = sum((l[2] for e in entries if frm <= e['date'] <= to for l in e['lines'] if l[0] == c), Decimal(0))
        o = net(c, before)
        if deb or cre or o:
            out[c] = [f(o), f(deb), f(cre), f(o + deb - cre)]
    return out


def band(due_date, day):
    late = (date.fromisoformat(day) - date.fromisoformat(due_date)).days
    return 0 if late <= 0 else 1 if late <= 30 else 2 if late <= 60 else 3 if late <= 90 else 4


def aging(day):
    """TAX "Who owes us": five bands, due today is not yet due."""
    out = {'patients': OrderedDict(), 'insurers': OrderedDict(), 'suppliers': OrderedDict()}

    def add(tab, party, due_date, amount):
        if amount > 0:
            out[tab].setdefault(party, [Decimal(0)] * 5)[band(due_date, day)] += amount
    for inv in invoices.values():
        if inv['status'] == 'issued':
            add('patients', inv['patient_name'], inv['date'], due(inv))
            if inv['insurer_name']:
                add('insurers', inv['insurer_name'], str(date.fromisoformat(inv['date']) + timedelta(days=TERMS[inv['insurer_name']])), ins_due(inv))
    for b in bills.values():
        if b['status'] == 'posted':
            paid = b['paid']
            for d, amount in b['plan']:                                                    # FA: money paid goes to the oldest installment first
                part = min(paid, amount)
                paid -= part
                add('suppliers', b['supplier'], d, amount - part)
    for tab, code, sign in (('patients', '1100', 1), ('insurers', '1110', 1), ('suppliers', '2000', -1)):
        assert sum(sum(v) for v in out[tab].values()) == net(code) * sign, (tab, out[tab], net(code))
    return {tab: OrderedDict((k, [f(x) for x in v]) for k, v in rows.items()) for tab, rows in out.items()}


def tax(month_from, month_to):
    """TAX "VAT": sales minus purchases, less what was paid to the tax office."""
    mine = {id(p['entry']) for p in tax_paid} | {('undo', p['key']) for p in tax_paid}
    office = {i for i, e in enumerate(events) if e['do'] in ('pay_tax', 'void_tax')}
    m = lambda code, side, frm, to: sum((l[side] for e in entries if e['event'] not in office and frm <= e['date'] <= to for l in e['lines'] if l[0] == code), Decimal(0))
    paid = lambda kind: sum((p['amount'] for p in tax_paid if p['kind'] == kind and p['status'] == 'posted' and month_from <= p['date'] <= month_to), Decimal(0))
    issued = [i for i in invoices.values() if i['status'] == 'issued' and not i['opening'] and month_from <= i['date'] <= month_to]
    out = m('2100', 2, month_from, month_to) - m('2100', 1, month_from, month_to)
    inp = m('1150', 1, month_from, month_to) - m('1150', 2, month_from, month_to)
    return OrderedDict(
        taxable_sales=f(sum((l['net'] for i in issued for l in i['lines'] if l['taxable']), Decimal(0))), exempt_sales=f(sum((l['net'] for i in issued for l in i['lines'] if not l['taxable']), Decimal(0))),
        # TAX: "sales cancelled or refunded", before VAT: credit notes and the sessions a cancelled package never gave
        refunded=f(sum((n['base'] for n in notes if month_from <= n['date'] <= month_to), Decimal(0)) + sum((p['released'] - p['vat_back'] for p in packs.values() if p['status'] == 'cancelled' and month_from <= p['closed'] <= month_to), Decimal(0))),
        output=f(out), input=f(inp), paid=f(paid('vat')), position=f(out - inp - paid('vat')),
        withheld_by_us=f(m('2150', 2, month_from, month_to) - m('2150', 1, month_from, month_to)), paid_over=f(paid('wht')), we_owe=f(-net('2150')), withheld_from_us=f(net('1160', month_to, month_from)), to_collect=f(net('1160')))


def report(frm, to):
    """REP: by doctor, service and patient from the issued invoices of the stretch (subtotal less discount, before VAT). What the
    clinic brought with it on the first day (opening balances) is not a sale of the stretch and no money was received for it."""
    ours = [i for i in invoices.values() if i['status'] == 'issued' and not i['opening'] and frm <= i['date'] <= to]
    net_of = lambda i: i['subtotal'] - i['discount_amount']
    total = lambda rows: sum(rows, Decimal(0))
    group = lambda key, value: OrderedDict((k, [sum(1 for i in ours if key(i) == k), f(total(value(i) for i in ours if key(i) == k))]) for k in OrderedDict.fromkeys(key(i) for i in ours) if k)
    # REP: the branches add up to the net revenue of the month, so their revenue is the one of the statement, not of the invoices
    branches = group(lambda i: i['branch'], net_of)
    for name, row in branches.items():
        row[1] = income(frm, to, name)['net_revenue']
    services_sold = OrderedDict()
    for i in ours:
        for l in i['lines']:
            row = services_sold.setdefault(l.get('package') or l['service'], [0, Decimal(0)])
            row[0] += l['qty']
            row[1] += l['net']
    taken = [p for p in payments.values() if p['status'] == 'posted' and p['kind'] in ('payment', 'advance') and frm <= p['date'] <= to]
    drawers = [x for x in shifts.values() if frm <= x['date'] <= to]
    sent = [c for c in claims.values() if frm <= c['date'] <= to]
    of = lambda c, what: total((l[what] or Decimal(0)) for l in c['lines'].values())
    answered = [c for c in sent if c['status'] == 'approved']
    return OrderedDict(
        invoices=len(ours), average=f(total(net_of(i) for i in ours) / len(ours)) if ours else 0.0, invoiced=f(total(net_of(i) for i in ours)),
        by_doctor=group(lambda i: i['doctor'], net_of), by_branch=branches, by_insurer=group(lambda i: i['insurer_name'], lambda i: i['insurer']), by_patient=group(lambda i: i['patient_name'], net_of),
        by_service=OrderedDict((k, [q, f(v)]) for k, (q, v) in services_sold.items()),
        collected=f(total(p['amount'] for p in taken)), by_day=OrderedDict((d, f(total(p['amount'] for p in taken if p['date'] == d))) for d in sorted({p['date'] for p in taken})),
        by_method=OrderedDict((m, f(total(p['amount'] for p in taken if p['method'] == m))) for m in ('cash', 'card', 'wallet', 'transfer')),
        refunds=f(total(p['amount'] for p in payments.values() if p['kind'] == 'refund' and frm <= p['date'] <= to)),
        shifts=len(drawers), variance=f(total(x.get('variance', Decimal(0)) for x in drawers)),
        claimed=f(total(of(c, 'claimed') for c in sent)), claims_paid=f(total(of(c, 'paid') for c in sent)), rejected=f(total(of(c, 'claimed') - of(c, 'approved') for c in answered)),
    )


def shot(name, day):
    """Everything the screens show at this moment."""
    m = day[:7]
    first = m + '-01'
    issued = [(k, i) for k, i in invoices.items() if i['status'] == 'issued']
    ours = [(k, i) for k, i in issued if first <= i['date'] <= day and not i['opening']]
    s = OrderedDict(day=day)
    s['trial'] = trial(day)
    s['ledger'] = ledger(first, day)
    s['income'] = {'month': income(first, day), 'year': income(day[:4] + '-01-01', day), 'month_maadi': income(first, day, A), 'month_heliopolis': income(first, day, B)}
    s['balance'] = balance(day)
    s['cash_flow'] = {'month': cash_flow(first, day), 'year': cash_flow(day[:4] + '-01-01', day)}
    s['aging'] = aging(today())                 # the page always shows how late it is today
    s['cash'] = OrderedDict(maadi=f(net('1000', day, branch=A)), heliopolis=f(net('1000', day, branch=B)), bank=f(net('1010', day)), all=f(cash_of(day)))
    s['receivables'] = OrderedDict(patients=f(net('1100', day)), insurers=f(net('1110', day)))
    s['payables'] = f(-net('2000', day))
    s['invoices'] = OrderedDict((k, OrderedDict(status=i['status'], total=f(i['total']), subtotal=f(i['subtotal']), discount=f(i['discount_amount']), vat=f(i['vat']), patient=f(i['patient']), insurer=f(i['insurer']), wht=f(i['wht']),
                                paid=f(i['paid']), credited=f(i['credited']), due=f(due(i)) if i['status'] == 'issued' else 0.0, insurer_paid=f(i['ins_paid']), insurer_credited=f(i['ins_credited']),
                                insurer_off=f(i['ins_off']), insurer_due=f(ins_due(i)) if i['status'] == 'issued' else 0.0)) for k, i in invoices.items())
    s['receipts'] = OrderedDict((k, OrderedDict(status=p['status'], method=p['method'], amount=f(p['amount']), cleared=f(p['cleared']), fx=f(p['fx']))) for k, p in payments.items() if '/' not in k)
    s['notes'] = OrderedDict((n['key'], OrderedDict(total=f(n['total']), vat=f(n['vat']), patient=f(n['patient']), insurer=f(n['insurer']), refund=f(n['refund']))) for n in notes)
    s['credit'] = OrderedDict((k, f(v)) for k, v in credit.items())
    s['shifts'] = OrderedDict((k, OrderedDict(open=x['open'], cash_in=f(x['in']['cash']), cash_out=f(x['out']['cash']), card=f(x['in']['card'] - x['out']['card']), transfer=f(x['in']['transfer'] - x['out']['transfer']),
                              expected=f(x['float'] + x['in']['cash'] - x['out']['cash']), counted=f(x['counted']) if 'counted' in x else None, variance=f(x['variance']) if 'variance' in x else None)) for k, x in shifts.items())
    s['packages'] = OrderedDict((k, OrderedDict(status=p['status'], given=p['given'], value=f(p['value']), earned=f(p['earned']), unearned=0.0 if p['status'] == 'cancelled' else f(p['value'] - p['earned']))) for k, p in packs.items())
    s['claims'] = OrderedDict((k, OrderedDict(claimed=f(sum(l['claimed'] for l in c['lines'].values())), approved=f(sum(l['approved'] or 0 for l in c['lines'].values())), paid=f(sum(l['paid'] for l in c['lines'].values())),
                              written_off=f(sum(l['off'] for l in c['lines'].values())))) for k, c in claims.items())
    s['claim_payments'] = OrderedDict((k, OrderedDict(gross=f(p['gross']), tax=f(p['tax']), net=f(p['gross'] - p['tax']), status=p['status'])) for c in claims.values() for k, p in c['payments'].items())
    s['bills'] = OrderedDict((k, OrderedDict(status=b['status'], owed=f(b['owed']), paid=f(b['paid']), left=f(b['owed'] - b['paid']) if b['status'] == 'posted' else 0.0)) for k, b in bills.items())
    s['doctors'] = OrderedDict((d, OrderedDict(earned=f(sum((x['total'] for x in statements if x['doctor'] == d and x['status'] == 'accrued'), Decimal(0))), month=f(sum((x['total'] for x in statements if x['doctor'] == d and x['status'] == 'accrued' and x['date'] >= first), Decimal(0))),
                               owed=f(owed_doctor[d]), waiting=f(sum((commission_of(i) if i['status'] == 'issued' else Decimal(0)) - earned[d][k] for k, i in invoices.items() if i['doctor'] == d and i['status'] != 'draft')),
                               revenue=f(sum((i['subtotal'] - i['discount_amount'] for k, i in ours if i['doctor'] == d), Decimal(0))), invoices=sum(1 for k, i in ours if i['doctor'] == d))) for d in terms)
    s['payer_mix'] = OrderedDict(patient=f(sum((i['patient'] for k, i in ours), Decimal(0))), insurer=f(sum((i['insurer'] for k, i in ours), Decimal(0))))
    s['tax'] = tax(first, day)
    s['assets'] = OrderedDict((k, OrderedDict(status=a['status'], cost=f(a['cost']), worn=f(a['before'] + a['worn']), value=f(a['cost'] - a['before'] - a['worn']))) for k, a in assets.items())
    s['loans'] = OrderedDict((k, f(sum(r['principal'] for r in l['rows'] if not r['paid']))) for k, l in loans.items())
    s['collected'] = OrderedDict((method, f(sum((p['amount'] for p in payments.values() if p['kind'] in ('payment', 'advance') and p['method'] == method and p['status'] == 'posted' and first <= p['date'] <= day), Decimal(0)))) for method in ('cash', 'card', 'transfer'))
    s['refunded'] = f(sum((p['amount'] for p in payments.values() if p['kind'] == 'refund' and first <= p['date'] <= day), Decimal(0)))
    s['expenses'] = f(sum((x['net'] + x['vat'] for x in expenses.values() if x['status'] == 'posted' and first <= x['date'] <= day), Decimal(0)))
    s['payroll'] = OrderedDict((k, OrderedDict((n, f(l[n])) for n in ('basic', 'overtime', 'absence', 'earnings', 'mine', 'theirs', 'tax', 'held', 'net', 'paid'))) for k, l in payroll.get('lines', {}).items())
    s['report'] = {'month': report(first, day), 'before': report('2035-11-01', '2035-11-30')}
    s['staff_cost'] = f(sum((l['earnings'] + l['theirs'] for l in payroll.get('lines', {}).values()), Decimal(0)))
    s['cash_by_month'] = {'2035-10': 0.0, '2035-11': f(cash_of('2035-11-30')), '2035-12': f(cash_of(day))}
    s['entries'] = sum(1 for e in entries if first <= e['date'] <= day)
    exec_shots[name] = s
    ev(now['at'], 'owner', 'shot', name=name)


# ═════════════════════════════════════════════════════════════════════════
#  THE STORY
# ═════════════════════════════════════════════════════════════════════════

now['at'] = '2035-11-01 09:00'
for k, (cat, price, taxable) in services.items():
    ev(now['at'], 'owner', 'service', key=k, category=cat, price=float(D(price)), taxable=taxable)
for k, (copay, prices, out) in contracts.items():
    ev(now['at'], 'owner', 'insurer', key=k, type='insurance' if k == 'mednet' else 'corporate', terms=TERMS[k], copay=copay, prices=prices, not_covered=out)
for k in ('pharma', 'alphascan', 'furnco'):
    ev(now['at'], 'owner', 'supplier', key=k)
for k, (service, n, price) in packages.items():
    ev(now['at'], 'owner', 'package', key=k, service=service, sessions=n, price=price, days=10 if k == 'clean4' else None)
ev(now['at'], 'owner', 'settings', currencies=['USD'])
for d, (percent, kinds, fees, _) in terms.items():
    ev(now['at'], 'owner', 'doctor_terms', doctor=d, percent=percent, kinds=kinds, fees=fees)
for name, ins in (('omar', None), ('mona', None), ('adam', None), ('basma', 'mednet'), ('karim', 'nile'), ('john', None), ('dina', None), ('farah', None), ('gamal', None), ('salma', None), ('hana', None), ('idris', None), ('layth', None), ('rana', None)):
    patient(name, ins)

EQUIPMENT = [('Ultrasound', 'medical', 24000, 6000), ('Autoclave', 'medical', 10000, 2999), ('Desks', 'furniture', 6000, 1500), ('Printer', 'furniture', 2000, 1400)]
wrong, _ = opening('2035-11-01 10:00', 'accountant', 'wrong', cash={A: 25000, B: 8000}, bank=140000, stock=5000, equipment=EQUIPMENT[:2], owing={'omar': 500}, advances={'mona': 200}, insurers={'mednet': 1000}, suppliers={'pharma': 2500})
ev('2035-11-01 10:30', 'accountant', 'clear_opening', key='wrong')
for e in wrong:
    undo(e)
_, equity = opening('2035-11-01 11:00', 'accountant', 'opening', cash={A: 20000, B: 8000}, bank=150000, stock=5000, equipment=EQUIPMENT, owing={'omar': 700}, advances={'mona': 300}, insurers={'mednet': 1500}, suppliers={'pharma': 2000})
credit['mona'] = D(300)
blank = dict(insurer_name=None, branch=None, date='2035-11-01', doctor=None, discount=0, currency='EGP', rate=D(1), lines=[], paid=Decimal(0), credited=Decimal(0), ins_paid=Decimal(0), ins_credited=Decimal(0), ins_off=Decimal(0),
             tax_taken=Decimal(0), status='issued', opening=True, claim=None, discount_amount=Decimal(0), vat=Decimal(0), wht=Decimal(0), history=[])
invoices['ob_omar'] = {**blank, 'patient_name': 'omar', 'subtotal': D(700), 'total': D(700), 'patient': D(700), 'insurer': Decimal(0)}
invoices['ob_mednet'] = {**blank, 'patient_name': None, 'insurer_name': 'mednet', 'subtotal': D(1500), 'total': D(1500), 'patient': Decimal(0), 'insurer': D(1500)}
bills['ob_pharma'] = {'supplier': 'pharma', 'owed': D(2000), 'paid': Decimal(0), 'plan': [('2035-11-01', D(2000))], 'status': 'posted', 'entry': None, 'vat': Decimal(0), 'wht': Decimal(0), 'date': '2035-11-01', 'branch': None, 'pays': {}}

# November: a little business, so December has a month to be compared with
shift('2035-11-10 09:00', 'cashier_a', 'SA0', A, 1000)
invoice('2035-11-10 10:00', 'cashier_a', 'N1', 'adam', A, [('consult', 1)], doctor='layla')
collect('2035-11-10 10:10', 'cashier_a', 'R0', 'N1', 'cash', 500)
close_shift('2035-11-10 18:00', 'cashier_a', 'SA0')
expense('2035-11-15 12:00', 'accountant', 'E0', 'Rent', '5300', 1000, A, 'bank')

# 1 December: the year up to November is closed, the equipment list is typed, people are hired
for m in range(1, 12):
    ev(f'2035-12-01 08:{m:02d}', 'auditor', 'close_month', month=f'2035-{m:02d}', open_items=False)
asset('2035-12-01 10:00', 'accountant', 'ultrasound', A, 'medical', 24000, 3, 'opening', accumulated=6000, start='2035-12')
asset('2035-12-01 10:05', 'accountant', 'autoclave', B, 'medical', 10000, 1, 'opening', salvage=1000, accumulated=2999, start='2035-12')
asset('2035-12-01 10:10', 'accountant', 'desks', B, 'furniture', 6000, 4, 'opening', accumulated=1500, start='2035-12')
asset('2035-12-01 10:15', 'accountant', 'printer', A, 'furniture', 2000, 2, 'opening', accumulated=1400, start='2035-12')
employee('2035-12-01 11:00', 'nora', A, 9000, '2034-01-01', allowance=1000, deduction=250, insured=8000, tax=300)
ev('2035-12-01 11:30', 'accountant', 'pay_rules', **rules)

# 2 December
shift('2035-12-02 08:30', 'cashier_a', 'SA1', A, 1000)
shift('2035-12-02 08:30', 'cashier_b', 'SB1', B, 500)
invoice('2035-12-02 09:00', 'cashier_a', 'I1', 'adam', A, [('consult', 1), ('dressing', 2)], doctor='layla')
collect('2035-12-02 09:10', 'cashier_a', 'R1x', 'I1', 'cash', 350)
void_receipt('2035-12-02 09:15', 'cashier_a', 'R1x')
collect('2035-12-02 09:20', 'cashier_a', 'R1', 'I1', 'cash', 300)
collect('2035-12-02 09:25', 'cashier_a', 'R2', 'I1', 'card', 399.98)
invoice('2035-12-02 10:00', 'cashier_a', 'I2', 'basma', A, [('laser', 1), ('consult', 1), ('xray', 1)], doctor='layla')
collect('2035-12-02 10:10', 'cashier_a', 'R3', 'I2', 'cash', 668)
invoice('2035-12-02 11:00', 'cashier_b', 'I3', 'karim', B, [('filling', 1), ('consult', 1)], doctor='sami')
collect('2035-12-02 11:10', 'cashier_b', 'R4', 'I3', 'card', 126)
invoice('2035-12-02 12:00', 'cashier_b', 'I4', 'john', B, [('implant', 1)], doctor='sami', currency='USD', rate=50)
collect('2035-12-02 12:10', 'cashier_b', 'R5', 'I4', 'cash', 40, currency='USD', rate=52)
collect('2035-12-02 12:15', 'cashier_b', 'R6', 'I4', 'transfer', 60, currency='USD', rate=49)
collect('2035-12-02 13:00', 'cashier_a', 'R7', 'ob_omar', 'cash', 450)
advance('2035-12-02 13:10', 'cashier_a', 'V1', 'gamal', 'cash', 120)
void_receipt('2035-12-02 13:15', 'cashier_a', 'V1')
close_shift('2035-12-02 19:00', 'cashier_a', 'SA1', -50)
close_shift('2035-12-02 19:05', 'cashier_b', 'SB1', 5.5)

# 3 and 4 December
shift('2035-12-03 08:30', 'cashier_a', 'SA2', A, 1000)
shift('2035-12-03 08:30', 'cashier_b', 'SB2', B, 500)
asset('2035-12-03 09:00', 'owner', 'laser_machine', A, 'medical', 60000, 5, 'purchase', funding='loan', paid_from='bank', down=10000, lender='Nile Bank',
      rows=[('2035-12-20', 10000, 400), ('2036-01-20', 20000, 300), ('2036-02-20', 20000, 150.5)])
asset('2035-12-03 09:10', 'accountant', 'chairs', B, 'furniture', 3600, 3, 'purchase', funding='credit', paid_from='cash', down=600, supplier='furnco', plan=[('percent', 40, '2035-12-20'), ('percent', 60, '2036-01-20')])
asset('2035-12-03 09:20', 'accountant', 'tv', A, 'furniture', 900, 3, 'purchase', paid_from='owner')
asset('2035-12-03 09:25', 'owner', 'server', None, 'furniture', 6000, 5, 'purchase', funding='loan', paid_from='bank', down=1000, lender='Delta Bank', rows=[('2035-12-20', 5000, 60)])
asset('2035-12-03 09:30', 'accountant', 'mistake', A, 'furniture', 1000, 2, 'purchase', paid_from='cash')
invoice('2035-12-03 10:00', 'cashier_a', 'I7', 'basma', A, [('laser', 1), ('consult', 1)], doctor='layla')
collect('2035-12-03 10:05', 'cashier_a', 'R8', 'I7', 'cash', 318)
invoice('2035-12-03 11:00', 'cashier_b', 'I8', 'salma', B, [('filling', 1)], doctor='sami')
sell_package('2035-12-03 12:00', 'cashier_a', 'P1', 'K1', 'hana', 'laser3', A, discount=10)
collect('2035-12-03 12:05', 'cashier_a', 'R9', 'K1', 'cash', 1026)
sell_package('2035-12-03 12:30', 'cashier_b', 'P2', 'K2', 'idris', 'clean4', B)
collect('2035-12-03 12:35', 'cashier_b', 'R10', 'K2', 'cash', 600)
sell_package('2035-12-03 13:00', 'cashier_a', 'P3', 'K3', 'layth', 'laser3', A)
collect('2035-12-03 13:05', 'cashier_a', 'R11', 'K3', 'card', 1140)
invoice('2035-12-03 14:00', 'cashier_a', 'I6', 'farah', A, [('laser', 2)])
collect('2035-12-03 14:05', 'cashier_a', 'R12', 'I6', 'cash', 2280)
remove_asset('2035-12-04 09:00', 'accountant', 'mistake')
advance('2035-12-04 10:00', 'cashier_a', 'V2', 'dina', 'transfer', 1500)
invoice('2035-12-04 10:30', 'cashier_a', 'I5', 'dina', A, [('laser', 1), ('dressing', 1)], doctor='layla', discount=15, approve='manager')
collect('2035-12-04 10:40', 'cashier_a', 'R13', 'I5', use_credit=1053.99)
give_back('2035-12-04 10:50', 'cashier_a', 'F1', 'dina', 'cash', 200)
invoice('2035-12-04 11:00', 'cashier_a', 'I9', 'rana', A, [('laser', 1)])
credit_note('2035-12-04 12:00', 'cashier_a', 'C1', 'I7', [(1, 1)], 'bank')
invoice('2035-12-04 13:00', 'cashier_a', 'I14', 'mona', A, [('consult', 1)])
collect('2035-12-04 13:05', 'cashier_a', 'R14', 'I14', 'cash', 200, use_credit=300)

# 5 to 9 December
ev('2035-12-05 09:00', 'accountant', 'back_to_draft', key='I8')
undo(invoices['I8']['entry'])
ev('2035-12-05 09:05', 'accountant', 'edit', key='I8', lines=[['filling', 2]])
invoices['I8']['lines'] = [line_of('filling', 2, None)]
work_out(invoices['I8'])
issue_it('2035-12-05 09:10', 'accountant', 'I8')
collect('2035-12-05 09:30', 'cashier_b', 'R15', 'I8', 'card', 750)
session('2035-12-05 10:00', 'cashier_a', 'P1')
session('2035-12-05 10:30', 'cashier_b', 'P2')
session('2035-12-05 11:00', 'cashier_a', 'P3')
bill('2035-12-05 12:00', 'accountant', 'B1', 'pharma', A, [('Professional fees', '5350', 700), ('Repairs & maintenance', '5330', 300)], '2035-12-25', True, True)
bill('2035-12-05 12:10', 'accountant', 'B2', 'pharma', B, [('Miscellaneous', '5900', 300)], '2035-12-31', True, False)
ev('2035-12-06 09:00', 'manager', 'cancel_invoice', key='I9')
invoices['I9']['status'] = 'cancelled'
undo(invoices['I9']['entry'])
cancel_bill('2035-12-06 09:30', 'accountant', 'B2')
expense('2035-12-06 10:00', 'manager', 'E1', 'Utilities', '5310', 1000, A, 'cash', vat=True)
credit_note('2035-12-06 11:00', 'manager', 'C2', 'I6', [(0, 1)], 'credit')
session('2035-12-07 10:00', 'cashier_a', 'P1')
session('2035-12-07 10:30', 'cashier_b', 'P2')
expense('2035-12-07 11:00', 'accountant', 'E2', 'Cleaning & supplies', '5340', 200, B, 'bank', vat=True)
expense('2035-12-07 11:30', 'accountant', 'E4', 'Utilities', '5310', 40, A, 'cash', short='SA1')       # the drawer was 50 short on the 2nd
void_session('2035-12-08 09:00', 'manager', 'P1')
void_expense('2035-12-08 09:30', 'accountant', 'E2')
void_expense('2035-12-08 09:40', 'accountant', 'E4', returned=True)

# the laboratory: a walk-in test and a scan done outside, both on one bill
ev('2035-12-08 10:00', 'lab', 'lab_request', key='L1', kind='lab', patient='adam', service='cbc')
ev('2035-12-08 10:05', 'lab', 'lab_start', key='L1')
ev('2035-12-08 10:10', 'lab', 'lab_request', key='L2', kind='radiology', patient='adam', service='xray')
ev('2035-12-08 10:15', 'lab', 'lab_start', key='L2')
ev('2035-12-08 11:00', 'lab', 'lab_release', key='L1')
ev('2035-12-08 11:30', 'lab', 'lab_release', key='L2', supplier='alphascan', cost=120)
e = post('2035-12-08', A, [('5020', 120, 0), ('2000', 0, 120)])                             # LAB: added to the bills we pay, account 5020
bills['outside'] = {'supplier': 'alphascan', 'owed': D(120), 'paid': Decimal(0), 'plan': [('2035-12-08', D(120))], 'status': 'posted', 'entry': e, 'vat': Decimal(0), 'wht': Decimal(0), 'date': '2035-12-08', 'branch': A, 'pays': {}}
ev('2035-12-08 11:40', 'cashier_a', 'find_draft', key='I12', patient='adam')
invoices['I12'] = work_out({**blank, 'patient_name': 'adam', 'branch': A, 'date': '2035-12-08', 'opening': False, 'status': 'draft', 'lines': [line_of('cbc', 1, None), line_of('xray', 1, None)], 'history': []})
issue_it('2035-12-08 11:45', 'cashier_a', 'I12')
collect('2035-12-08 11:50', 'cashier_a', 'R16', 'I12', 'cash', 530)
expense('2035-12-09 10:00', 'accountant', 'E3', 'Marketing', '5320', 450.55, B, 'bank')
shared_expense('2035-12-09 10:05', 'owner', 'E5', 'Marketing', '5320', 600, A)          # an ad for both branches, from the cash of maadi
shared_expense('2035-12-09 10:06', 'owner', 'E6', 'Marketing', '5320', 75, B)           # typed by mistake
void_expense('2035-12-09 10:07', 'owner', 'E6')

attendance('2035-12-10 08:00', 'nora', '2035-12-09', absent=True)
# the insurers
claim('2035-12-10 09:00', 'accountant', 'CL1', 'mednet', ['ob_mednet', 'I2', 'I7'])
claim('2035-12-10 09:30', 'accountant', 'CL2', 'nile', ['I3'])
pay_bill('2035-12-10 10:00', 'accountant', 'ob_pharma', 'Y0', 800, 'bank')
pay_bill('2035-12-10 10:10', 'accountant', 'B1', 'Y1', 500, 'cash')
attendance('2035-12-11 08:00', 'nora', '2035-12-10', overtime=4)
employee('2035-12-11 09:00', 'tarek', B, 6000, '2035-12-11')
pay_bill('2035-12-12 10:00', 'accountant', 'B1', 'Y2', 630, 'bank')
answer('2035-12-12 11:00', 'accountant', 'CL1', {'ob_mednet': 1500, 'I2': 1000, 'I7': 0})
void_bill_payment('2035-12-13 10:00', 'accountant', 'B1', 'Y2')
answer('2035-12-13 11:00', 'accountant', 'CL2', {'I3': 1129})
pay_bill('2035-12-14 10:00', 'accountant', 'B1', 'Y3', 400, 'bank')
claim_pay('2035-12-14 11:00', 'accountant', 'CL1', 'G1', 2000)
claim_void('2035-12-15 09:00', 'accountant', 'CL1', 'G1')
run_commissions('2035-12-15 12:00', 'accountant')
credit_note('2035-12-16 10:00', 'cashier_a', 'C3', 'I1', [(1, 1)], 'cash')
claim_pay('2035-12-16 11:00', 'accountant', 'CL1', 'G2', 2000)
claim_pay('2035-12-17 11:00', 'accountant', 'CL1', 'G3', 500)
write_off('2035-12-18 10:00', 'owner', 'CL1', 'I2', 272)
ev('2035-12-18 10:30', 'accountant', 'take_out', key='CL1', invoice='I7')
del claims['CL1']['lines']['I7']
claim('2035-12-19 09:00', 'accountant', 'CL3', 'mednet', ['I7'])
claim_pay('2035-12-20 09:00', 'accountant', 'CL2', 'G4', 1129, withheld=12)

# 20 to 30 December
expire_package('2035-12-20 09:30', 'owner', 'P2')
repay_loan('2035-12-20 10:00', 'accountant', 'laser_machine', 0, 'bank')
void_repayment('2035-12-20 11:00', 'accountant', 'laser_machine', 0)
repay_loan('2035-12-20 11:10', 'owner', 'server', 0, 'bank')                           # for both branches
void_repayment('2035-12-20 11:20', 'owner', 'server', 0)
repay_loan('2035-12-20 11:30', 'owner', 'server', 0, 'bank')
pay_tax('2035-12-20 12:00', 'accountant', 'T1', 'vat', 100, 'bank')
repay_loan('2035-12-21 10:00', 'accountant', 'laser_machine', 0, 'bank')
void_tax('2035-12-21 12:00', 'accountant', 'T1')
pay_tax('2035-12-21 12:30', 'accountant', 'T2', 'vat', 150, 'cash', cash_of=B)
pay_tax('2035-12-21 12:40', 'accountant', 'T3', 'wht', 10, 'bank')
cancel_package('2035-12-22 10:00', 'manager', 'P1')
pay_bill('2035-12-22 11:00', 'accountant', 'chairs', 'Y4', 1000, 'bank')
give_back('2035-12-22 12:00', 'cashier_a', 'F2', 'farah', 'cash', 400)
invoice('2035-12-23 10:00', 'cashier_a', 'I13', 'farah', A, [('consult', 1)])
collect('2035-12-23 10:05', 'cashier_a', 'R17', 'I13', use_credit=500)
movement('2035-12-23 11:00', 'manager', 'MV1', 'to_bank', 400, A, 'cash')
void_movement('2035-12-24 09:00', 'manager', 'MV1')
dispose('2035-12-24 10:00', 'accountant', 'desks', 'sold', 4800, 'cash')
dispose('2035-12-24 11:00', 'accountant', 'printer', 'scrapped')
dispose('2035-12-24 11:10', 'owner', 'server', 'sold', 5200, 'cash')                     # 6,000 in the books: a loss of 800 of no branch
run_commissions('2035-12-28 10:00', 'accountant')
cancel_commission('2035-12-28 11:00', 'accountant', 'layla')
run_commissions('2035-12-29 10:00', 'accountant', 'layla')
pay_doctor('2035-12-29 11:00', 'accountant', 'DP1', 'layla', 500, 'cash')
void_doctor('2035-12-30 09:00', 'accountant', 'DP1')
pay_doctor('2035-12-30 10:00', 'accountant', 'DP2', 'layla', 600, 'bank')
movement('2035-12-30 10:30', 'accountant', 'MV2', 'owner_out', 750.25, A, 'bank')
# an entry with no document: no screen makes one, so it is put in the books directly, then undone from the auditor's page
ev('2035-12-30 11:00', 'owner', 'manual_entry', key='M1', lines=[['5900', 80, 0], ['2400', 0, 80]])
e = post('2035-12-30', None, [('5900', 80, 0), ('2400', 0, 80)])
ev('2035-12-30 11:30', 'owner', 'reverse_entry', key='M1')
undo(e)

# 31 December
invoice('2035-12-31 09:00', 'cashier_a', 'I15', 'rana', A, [('consult', 1)], doctor='layla')
collect('2035-12-31 09:10', 'cashier_a', 'R18', 'I15', 'cash', 200)
invoice('2035-12-31 09:30', 'cashier_a', 'I16', 'gamal', A, [('consult', 2)], issue=False)
# sami is paid all he is owed, then the fillings of I8 (750 paid of 1,500) are given back: his fee of 100 is taken off, and he gives most of it back in Maadi
pay_doctor('2035-12-31 09:40', 'accountant', 'DP3', 'sami', float(owed_doctor['sami']), 'bank')
credit_note('2035-12-31 09:50', 'accountant', 'C4', 'I8', [(0, 2)], 'credit')
run_commissions('2035-12-31 10:00', 'accountant', 'sami')
receive_doctor('2035-12-31 10:10', 'accountant', 'DR1', 'sami', 100, 'cash', A)
void_doctor('2035-12-31 10:20', 'accountant', 'DR1')
receive_doctor('2035-12-31 10:30', 'accountant', 'DR2', 'sami', 60, 'cash', A)
receive_doctor('2035-12-31 10:40', 'accountant', 'DR3', 'sami', 15, 'bank', B)
shot('last_day', '2035-12-31')
close_shift('2035-12-31 18:00', 'cashier_a', 'SA2')
close_shift('2035-12-31 18:05', 'cashier_b', 'SB2')
payroll_post('2035-12-31 19:00', {'nora': 500})
payroll_cancel('2035-12-31 19:10')
payroll_post('2035-12-31 19:20', {'nora': 500})
payroll_pay('2035-12-31 19:30', 'W1', ['nora', 'tarek'], 'bank')
payroll_void('2035-12-31 19:40', 'W1')
payroll_pay('2035-12-31 19:50', 'W2', ['nora'], 'bank')
movement('2035-12-31 19:55', 'accountant', 'MV3', 'insurance', 1000, A, 'cash')           # of the 2,380 held back for nora: 11% and 18.75% of 8,000
depreciate('2035-12-31 20:00', 'accountant', '2035-12')
cancel_depreciation('2035-12-31 20:10', 'accountant')
depreciate('2035-12-31 20:20', 'accountant', '2035-12')
ev('2035-12-31 20:30', 'accountant', 'adjust', key='J1', memo='Audit fees of the year', lines=[['5350', 750, 0], ['2400', 0, 750]])
ev('2035-12-31 20:40', 'owner', 'approve_adjustment', key='J1')
post('2035-12-31', None, [('5350', 750, 0), ('2400', 0, 750)])
ev('2035-12-31 20:50', 'accountant', 'adjust', key='J2', memo='Not accepted', lines=[['5900', 90, 0], ['2400', 0, 90]])
ev('2035-12-31 20:55', 'owner', 'reject_adjustment', key='J2')
shot('month_done', '2035-12-31')

# 1 January: the VAT return, the year, the month
ev('2036-01-01 09:00', 'accountant', 'file_vat', month='2035-12')
ev('2036-01-01 09:10', 'owner', 'reopen_vat', month='2035-12')
ev('2036-01-01 09:20', 'accountant', 'file_vat', month='2035-12')


def year_entry():
    """END "Year-end": the year's income and costs are cleared, the profit moves into retained earnings."""
    lines, profit = [], Decimal(0)
    for c in accounts():
        if c[0] in '45':
            v = net(c, '2035-12-31', '2035-01-01', skip_closing=True)
            lines.append((c, max(-v, 0), max(v, 0)))
            profit -= v
    return lines + [('3900', max(-profit, 0), max(profit, 0))]


ev('2036-01-01 10:00', 'auditor', 'close_year', year=2035)
e = post('2035-12-31', None, year_entry(), closing=True)
ev('2036-01-01 10:10', 'auditor', 'reopen_year', year=2035)
undo(e, '2035-12-31')                                                                       # END decision 4: also dated 31 December
ev('2036-01-01 10:20', 'auditor', 'close_year', year=2035)
post('2035-12-31', None, year_entry(), closing=True)
ev('2036-01-01 10:30', 'auditor', 'close_month', month='2035-12', open_items=True)
shot('year_closed', '2035-12-31')
exec_shots['new_year'] = OrderedDict(day='2036-01-01', balance=balance('2036-01-01'), trial=trial('2036-01-01'), income=income('2036-01-01', '2036-01-01'), aging=aging('2036-01-01'))
ev('2036-01-01 11:00', 'owner', 'shot', name='new_year')

assert all(a['at'] <= b['at'] for a, b in zip(events, events[1:])), 'the story must be told in order'

out = OrderedDict([
    ('_about', 'Written by make.py from the rules in docs/. Do not edit by hand. Money the finance expert confirms: the rules, not these numbers.'),
    ('events', events), ('expect', expect), ('equity', f(equity)), ('shots', exec_shots),
])
text = json.dumps(out, indent=1, ensure_ascii=False) + '\n'
if '--print' in sys.argv:
    sys.stdout.write(text)
else:
    Path(__file__).with_name('month.json').write_text(text, encoding='utf-8')
