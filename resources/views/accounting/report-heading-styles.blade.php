/* Shared by the admin workspace and read-only Accounting reports. */
.accounting-report-heading {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: .4rem 1rem;
    margin: .25rem 0 .65rem;
    padding: .5rem .75rem;
    border-inline-start: 3px solid var(--vxw-accent, #7c3aed);
    border-radius: .4rem;
    background: var(--report-tint, #f3edfc);
}
.accounting-report-heading h1,
.accounting-report-heading h2 {
    margin: 0;
    color: inherit;
    font-size: 1.05rem;
    font-weight: 700;
    line-height: 1.25;
}
.accounting-report-heading p,
.accounting-report-heading span {
    margin: .15rem 0 0;
    color: var(--report-muted, #625975);
    font-size: .8rem;
    line-height: 1.4;
}
.accounting-report-period {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: .15rem .6rem;
    min-width: 0;
    font-size: .8rem;
}
.accounting-report-period strong,
.accounting-report-period span { overflow-wrap: anywhere; }
.accounting-report-period span { margin: 0; }
.accounting-report-heading a:focus-visible,
.accounting-tabs a:focus-visible,
.report-switch a:focus-visible {
    outline: 2px solid var(--vxw-accent, #7c3aed);
    outline-offset: 2px;
}

.accounting-report-notes {
    margin: 0 0 1rem;
    border: 1px solid var(--report-border, #ded8ed);
    border-radius: .65rem;
    padding: .65rem .85rem;
}
.accounting-report-notes summary { cursor: pointer; font-weight: 650; }
.accounting-report-notes p { margin: .55rem 0 0; max-width: 75ch; }

.accounting-profit-review {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: .75rem 1.5rem;
    margin: 0 0 1rem;
    padding: .9rem 1rem;
    border: 1px solid var(--report-border, #ded8ed);
    border-inline-start: 4px solid #a56811;
    border-radius: .75rem;
    background: var(--report-panel, #fff);
}
.accounting-profit-review p { margin: .2rem 0 0; color: var(--report-muted, #625975); }
.accounting-profit-review a { font-weight: 650; text-decoration: underline; }
#monthly-profit-loss, #expense-editor { scroll-margin-top: 6rem; }
