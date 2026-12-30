/* Ties the name of a field to the field (.fld > label + input), so a screen reader says it and a click on the name goes to the field.
   One place for every form: fields that appear later (v-if) are tied when they appear. */
let last = 0;

const tie = () => {
    for (const label of document.querySelectorAll('.fld > label')) {
        if (label.control && label.parentElement.contains(label.control)) continue;
        const field = label.parentElement.querySelector('input:not([type=hidden]), select, textarea');
        if (!field) continue;
        field.id ||= `fld-${++last}`;
        label.htmlFor = field.id;
    }
};

export function tieLabels() {
    tie();
    const watch = new MutationObserver(tie);
    watch.observe(document.body, { childList: true, subtree: true });
    return watch;
}
