/** The age of a patient in words: "47 years", "3 months", "Newborn". Empty when the date of birth is not known. */
export function ageText(t, patient) {
    const { n, unit } = patient?.age_in ?? { n: patient?.age ?? null, unit: 'year' };
    if (n === null) return '';
    if (unit === 'day' && n === 0) return t('pt_age_newborn');
    if (n === 1) return t(`pt_age_${unit}`);
    if (unit === 'year') return `${n} ${t('pt_years')}`;
    return t(`pt_age_${unit}s${n === 2 ? '_two' : n <= 10 ? '_few' : ''}`, { n });      // Arabic says two, 3 to 10 and more in three ways
}

/** The same in a list or a column that is headed "Age": years stay a bare number. */
export const ageShort = (t, patient) => ((patient?.age_in?.unit ?? 'year') === 'year' ? patient?.age ?? '' : ageText(t, patient));
