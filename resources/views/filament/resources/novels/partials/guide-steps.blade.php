{{-- 引导建书有七个步骤：收紧步骤条，宽度不够时把序号放到名称上方。 --}}
<style>
    @media (min-width: 48rem) {
        .nf-guide { container-type: inline-size; }
        .nf-guide .fi-sc-wizard-header { grid-auto-columns: minmax(0, auto); }
        .nf-guide .fi-sc-wizard-header .fi-sc-wizard-header-step .fi-sc-wizard-header-step-btn {
            flex: 1;
            justify-content: center;
            gap: 0.5rem;
            padding: 0.75rem 1.5rem 0.75rem 1.25rem;
        }
        .nf-guide .fi-sc-wizard-header .fi-sc-wizard-header-step .fi-sc-wizard-header-step-btn .fi-sc-wizard-header-step-icon-ctn {
            width: 2rem;
            height: 2rem;
        }
        @container (max-width: 72rem) {
            .nf-guide .fi-sc-wizard-header .fi-sc-wizard-header-step .fi-sc-wizard-header-step-btn {
                flex-direction: column;
                gap: 0.35rem;
                padding: 0.6rem 0.4rem;
                text-align: center;
            }
            .nf-guide .fi-sc-wizard-header .fi-sc-wizard-header-step .fi-sc-wizard-header-step-separator { display: none; }
            .nf-guide .fi-sc-wizard-header .fi-sc-wizard-header-step + .fi-sc-wizard-header-step {
                border-inline-start: 1px solid color-mix(in srgb, var(--gray-400) 40%, transparent);
            }
            .nf-guide .fi-sc-wizard-header .fi-sc-wizard-header-step .fi-sc-wizard-header-step-btn .fi-sc-wizard-header-step-text {
                width: auto;
                justify-items: center;
            }
        }
    }
</style>
