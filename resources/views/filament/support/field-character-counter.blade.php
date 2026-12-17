@php
    $counterMode = $counterMode ?? 'limited';
    $softLimit = $softLimit ?? null;
    $hardLimit = $hardLimit ?? null;
    $helperText = $helperText ?? null;
    $skuMagentoWarning = (bool) ($skuMagentoWarning ?? false);
    $storedEan = (string) ($storedEan ?? '');
    $checksumWarningMessage = $checksumWarningMessage ?? null;
@endphp
<div
    @class([
        'bp-field-character-counter',
        'text-xs leading-snug',
        'mt-1',
    ])
    x-data="{
        length: 0,
        mode: @js($counterMode),
        soft: @js($softLimit),
        hard: @js($hardLimit),
        skuMagentoWarning: @js($skuMagentoWarning),
        storedEan: @js($storedEan),
        checksumWarningMessage: @js($checksumWarningMessage),
        currentValue: @js($storedEan),
        init() {
            this.$nextTick(() => this.bindInput());
        },
        bindInput() {
            const wrapper = this.$el.closest('[data-field-wrapper]');
            if (! wrapper) {
                return;
            }
            const update = () => {
                if (this.mode === 'rich') {
                    const editor = wrapper.querySelector('[contenteditable=\'true\']')
                        ?? wrapper.querySelector('.ProseMirror')
                        ?? wrapper.querySelector('[role=\'textbox\']');
                    const text = editor ? (editor.innerText ?? editor.textContent ?? '') : '';
                    this.length = [...text].length;
                    return;
                }
                const input = wrapper.querySelector('input:not([type=hidden]), textarea');
                const value = input ? (input.value ?? '') : '';
                this.currentValue = value;
                this.length = [...value].length;
            };
            wrapper.addEventListener('input', update, true);
            wrapper.addEventListener('keyup', update, true);
            update();
            if (this.mode === 'rich') {
                const observer = new MutationObserver(() => update());
                observer.observe(wrapper, { childList: true, subtree: true, characterData: true });
                const editor = wrapper.querySelector('[contenteditable=\'true\']')
                    ?? wrapper.querySelector('.ProseMirror');
                if (! editor) {
                    [100, 300, 800].forEach((delay) => {
                        setTimeout(() => update(), delay);
                    });
                }
            }
        },
        get remaining() {
            if (this.hard === null) {
                return null;
            }
            return Math.max(0, this.hard - this.length);
        },
        get overHard() {
            return this.hard !== null && this.length > this.hard;
        },
        get overSoft() {
            return this.soft !== null && this.length > this.soft;
        },
        get label() {
            if (this.mode === 'rich' || (this.hard === null && this.mode === 'unlimited')) {
                return this.length + ' знаків';
            }
            return 'Залишилось ' + this.remaining + ' з ' + this.hard;
        },
        get toneClass() {
            if (this.overHard) {
                return 'text-danger-600 dark:text-danger-400 font-medium';
            }
            if (this.overSoft) {
                return 'text-warning-600 dark:text-warning-400';
            }
            return 'text-gray-500 dark:text-gray-400';
        },
        get showChecksumWarning() {
            return Boolean(this.checksumWarningMessage)
                && this.storedEan !== ''
                && this.currentValue === this.storedEan;
        },
    }"
>
    @if (filled($helperText))
        <p class="mb-0.5 text-gray-500 dark:text-gray-400">{{ $helperText }}</p>
    @endif
    <p :class="toneClass">
        @if ($counterMode === 'rich')
            <span x-text="length + ' знаків'">0 знаків</span>
        @elseif ($hardLimit !== null)
            Залишилось <span x-text="remaining">{{ $hardLimit }}</span> з {{ $hardLimit }}
        @else
            <span x-text="length + ' знаків'">0 знаків</span>
        @endif
        <span
            x-show="skuMagentoWarning && soft !== null && length > soft"
            x-cloak
            class="ms-1 text-warning-600 dark:text-warning-400"
        >У Magento може не поміститись</span>
        <span
            x-show="overSoft && ! overHard"
            x-cloak
            class="ms-1 text-warning-600 dark:text-warning-400"
        >Довше рекомендованого</span>
    </p>
    @if (filled($checksumWarningMessage))
        <p
            x-show="showChecksumWarning"
            x-cloak
            x-text="checksumWarningMessage"
            class="mt-0.5 text-warning-600 dark:text-warning-400"
        >{{ $checksumWarningMessage }}</p>
    @endif
</div>