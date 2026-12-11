.accounting-report-heading {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    margin: .8rem 0 1rem;
    padding: clamp(1rem, 3vw, 1.75rem);
    border: 1px solid #664891;
    border-radius: 1rem;
    background: linear-gradient(120deg, #25143f, #4b2775);
    color: #fff;
}
.accounting-report-heading h1,
.accounting-report-heading h2 {
    margin: 0;
    color: inherit;
    font-size: clamp(1.45rem, 3vw, 2rem);
    font-weight: 750;
    line-height: 1.16;
    letter-spacing: -.025em;
}
.accounting-report-heading p,
.accounting-report-heading span {
    margin: .4rem 0 0;
    color: #eee4fa;
    line-height: 1.5;
}
.accounting-report-period {
    min-width: 0;
    border-left: 2px solid #ceb1ef;
    padding-inline-start: .8rem;
}
.accounting-report-period strong,
.accounting-report-period span { display: block; overflow-wrap: anywhere; }
.accounting-report-period span { font-size: .82rem; }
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
