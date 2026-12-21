<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Checkout;

use LiddieFOSSBilling\I18n\Text;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;

/**
 * Renders the checkout box inside FOSSBilling's payment page (client theme, Bootstrap 5).
 * The box carries its own title ("Pay with crypto"); its stylesheet hides FOSSBilling's generic
 * "Processing Payment..." card header on the card that holds it (see style()).
 * Every dynamic value is escaped; the only script is the redirect to the Liddie checkout,
 * whose URL the SDK already validated as an HTTPS Liddie checkout link.
 */
final class CheckoutRenderer
{
    /**
     * @param string $adapterBaseUrl Public URL of the adapter directory (library/Payment/Adapter/Liddie/), with a trailing slash.
     *     Logos are under assets/, coin icons under the core icon set liddie-core/assets/coins/.
     * @param string $pickerAction URL of the FOSSBilling payment page for this invoice and gateway.
     * @param bool $testMode True while the gateway runs in the Liddie sandbox: the payer reads the
     *     core test-mode notice (Terms::TEST_MODE_NOTICE) on every view.
     */
    public function __construct(
        private readonly string $adapterBaseUrl,
        private readonly string $pickerAction,
        private readonly string $invoiceTotal,
        private readonly string $invoiceCurrency,
        private readonly bool $autoRedirect,
        private readonly bool $testMode = false,
    ) {
    }

    public function render(CheckoutView $view): string
    {
        $html = '<div class="liddie-checkout" data-liddie-status="' . self::e($view->kind) . '"'
            . ($view->kind === CheckoutView::REFUSED && $view->reason !== null && preg_match('/^[a-z_]{1,32}$/D', $view->reason) === 1 ? ' data-liddie-reason="' . self::e($view->reason) . '"' : '')
            . '>';
        $html .= self::style();
        $html .= '<div class="liddie-head">'
            . '<img class="liddie-logo liddie-logo-light" src="' . self::e($this->adapterBaseUrl . 'assets/liddie.svg') . '" alt="Liddie" height="22">'
            . '<img class="liddie-logo liddie-logo-dark" src="' . self::e($this->adapterBaseUrl . 'assets/liddie-dark.svg') . '" alt="Liddie" height="22">'
            . '<h2 class="liddie-head-title">' . self::e(Text::checkout('title')) . '</h2>'
            . '</div>';
        if ($this->testMode) {
            $html .= '<p class="liddie-test-mode" role="note">' . self::e(Text::testMode()) . '</p>';
        }
        $html .= '<div class="liddie-total"><span>' . self::e(Text::checkout('invoice_total')) . '</span><strong>'
            . self::e($this->invoiceTotal . ' ' . $this->invoiceCurrency) . '</strong></div>';

        if ($view->message !== null) {
            $html .= '<div class="alert alert-' . self::e($view->tone ?? 'info') . ' liddie-message" role="' . ($view->kind === CheckoutView::REFUSED ? 'alert' : 'status') . '">'
                . ($view->label !== null ? '<strong class="liddie-status-label">' . self::e($view->label) . '</strong>' : '')
                . self::e($view->message)
                . ($view->kind === CheckoutView::STATUS ? self::figures($view->figures) : '')
                . ($view->kind === CheckoutView::STATUS && $view->note !== null ? '<p class="liddie-last-confirmed">' . self::e($view->note) . '</p>' : '') . '</div>';
        }

        $html .= match ($view->kind) {
            CheckoutView::CHOOSE => $this->picker($view, Text::checkout('intro')),
            CheckoutView::REFUSED => \count($view->coins) > 1 ? $this->picker($view, Text::checkout('other_currency')) : '',
            CheckoutView::REDIRECT => $this->redirect($view),
            CheckoutView::CONFIRM_SWITCH => $this->confirmSwitch($view),
            CheckoutView::PAY_AGAIN => '<div class="liddie-actions"><a class="btn btn-primary liddie-continue" href="' . self::e($this->pickerAction) . '">' . self::e(Text::checkout('continue')) . '</a></div>',
            default => '',
        };

        $html .= '<p class="liddie-foot">' . self::e(Text::checkout('secured')) . '</p>';

        return $html . '</div>';
    }

    private function picker(CheckoutView $view, string $intro): string
    {
        $html = '<form method="get" action="' . self::e($this->pickerAction) . '" class="liddie-picker">'
            . '<p class="liddie-intro">' . self::e($intro) . '</p>'
            . '<fieldset><legend class="liddie-sr">' . self::e(Text::checkout('choose')) . '</legend><div class="liddie-coins">';
        $first = null;
        foreach ($view->coins as $ticker) {
            if ($first === null && CoinCatalogue::isKnown($ticker) && !$view->isBlocked($ticker)) {
                $first = $ticker;
            }
        }
        foreach ($view->coins as $ticker) {
            if (!CoinCatalogue::isKnown($ticker)) {
                continue;
            }
            $id = 'liddie-coin-' . strtolower($ticker);
            $disabled = $view->isBlocked($ticker);
            // The coin picked (unless it was just refused), else the first coin that can be paid.
            $target = $view->selected !== null && !$view->isBlocked($view->selected) ? $view->selected : $first;
            $checked = !$disabled && $ticker === $target;
            $minimumText = $this->tileNote($view, $ticker, $disabled);
            $html .= '<input class="liddie-coin-input" type="radio" name="currency" id="' . self::e($id) . '" value="' . self::e($ticker) . '"'
                . ($checked ? ' checked' : '') . ($disabled ? ' disabled' : '')
                . ($minimumText !== null ? ' aria-describedby="' . self::e($id . '-min') . '"' : '') . '>'
                . '<label class="liddie-coin" for="' . self::e($id) . '">'
                . $this->coinIcon($ticker, 28)
                . '<span class="liddie-coin-text"><span class="liddie-coin-name">' . self::e(CoinCatalogue::label($ticker)) . '</span>'
                . ($minimumText !== null ? '<span class="liddie-coin-min' . ($disabled ? ' liddie-coin-min-below' : '') . '" id="' . self::e($id . '-min') . '">' . self::e($minimumText) . '</span>' : '')
                . '</span>'
                . '</label>';
        }
        $html .= '</div></fieldset>'
            . '<p class="liddie-hint">' . self::e(Text::checkout('network_fee')) . '</p>'
            . '<div class="liddie-actions"><button type="submit" class="btn btn-primary liddie-continue">' . self::e(Text::checkout('continue')) . '</button></div>'
            . '</form>';

        return $html;
    }

    /**
     * The line under a coin: its minimum ("Minimum 23.00 EUR", in the invoice currency) when the
     * total is below or close to it; for a disabled coin with no figure in the invoice currency,
     * Liddie's own USD minimum (core MinimumHint::quote(): "Minimum 25.00 USD", never a converted
     * figure); "Unavailable" for a coin that cannot be picked and has no figure to explain it;
     * nothing otherwise.
     */
    private function tileNote(CheckoutView $view, string $ticker, bool $disabled): ?string
    {
        $hint = $view->minimums[$ticker] ?? null;
        $quote = $hint?->quote();
        if ($hint !== null && $quote !== null && ($disabled || $hint->showsLine())) {
            $line = Text::minimumLine($quote['amount'], $quote['currency']);
            if ($line !== null) {
                return $line;
            }
        }

        return $disabled ? Text::coinUnavailable() : null;
    }

    /** The coin icon from the core icon set; nothing for a ticker without one. */
    private function coinIcon(string $ticker, int $size): string
    {
        $file = CoinCatalogue::icon($ticker);
        if ($file === null || preg_match('/^[a-z0-9_-]{1,32}\.svg$/D', $file) !== 1) {
            return '';
        }

        return '<img src="' . self::e($this->adapterBaseUrl . 'liddie-core/assets/coins/' . $file) . '" alt="" width="' . $size . '" height="' . $size . '">';
    }

    /**
     * Two plain links: keep the open payment (the same page with its coin, which resumes it),
     * or switch (the same page with the new coin and the confirm token, which cancels it).
     */
    private function confirmSwitch(CheckoutView $view): string
    {
        if ($view->openCoin === null || $view->selected === null || $view->switchToken === null) {
            return '';
        }

        return '<div class="liddie-switch">'
            . '<a class="btn btn-primary liddie-continue" href="' . self::e($this->withQuery(['currency' => $view->openCoin])) . '">' . self::e(Text::switchKeep($view->openCoin)) . '</a> '
            . '<a class="btn btn-outline-secondary liddie-switch-confirm" rel="nofollow" href="' . self::e($this->withQuery(['currency' => $view->selected, 'confirm_switch' => $view->switchToken])) . '">' . self::e(Text::switchConfirm($view->selected)) . '</a>'
            . '</div>';
    }

    /** @param array<string, string> $query */
    private function withQuery(array $query): string
    {
        return $this->pickerAction . (str_contains($this->pickerAction, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private function redirect(CheckoutView $view): string
    {
        $url = $view->checkoutUrl ?? '';
        // Only an absolute HTTPS link is ever rendered or followed (defence in depth: the core
        // already resolves it against the Liddie host).
        if (preg_match('#^https://[^\s"<>]+$#iD', $url) !== 1) {
            return '<p class="liddie-intro">' . self::e(Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::TEMPORARY, 'no checkout link'))) . '</p>';
        }
        if ($view->resumed && $view->notice !== null) {
            return $this->continuePartial($view, $url);
        }
        $html = '';
        if ($view->notice !== null) {
            $html .= '<div class="alert alert-warning liddie-message liddie-notice" role="status">' . self::e($view->notice) . self::figures($view->figures) . '</div>';
        }
        $html .= '<p class="liddie-intro">' . self::e($view->resumed ? Text::checkout('resume') : (\count($view->coins) === 0 ? Text::checkout('intro_hosted') : Text::checkout('redirecting'))) . '</p>';
        if ($view->selected !== null && CoinCatalogue::isKnown($view->selected)) {
            $html .= '<div class="liddie-selected">' . $this->coinIcon($view->selected, 24)
                . '<span>' . self::e(CoinCatalogue::label($view->selected)) . '</span></div>';
        }
        $html .= '<p class="liddie-hint">' . self::e(Text::checkout('network_fee')) . '</p>'
            . '<div class="liddie-actions"><a class="btn btn-primary liddie-continue" rel="noopener noreferrer" href="' . self::e($url) . '">' . self::e(Text::checkout('continue')) . '</a>';
        if ($view->coins !== [] && \count($view->coins) > 1 && !$view->resumed) {
            $html .= '<a class="btn btn-link liddie-change" href="' . self::e($this->pickerAction) . '">' . self::e(Text::checkout('other_currency')) . '</a>';
        }
        $html .= '</div>';
        if ($this->autoRedirect && !$view->resumed && $view->notice === null) {
            $json = json_encode($url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $html .= '<script>window.setTimeout(function () { window.location.assign(' . $json . '); }, 600);</script>';
        }

        return $html;
    }

    /**
     * A payment that already received part of the amount, continued: ONE block with the core
     * sentence, what was received and what remains, the coin and Continue to payment (no second
     * "already started" sentence). Never redirected automatically.
     */
    private function continuePartial(CheckoutView $view, string $url): string
    {
        $coin = $view->selected !== null && CoinCatalogue::isKnown($view->selected)
            ? '<div class="liddie-selected">' . $this->coinIcon($view->selected, 24) . '<span>' . self::e(CoinCatalogue::label($view->selected)) . '</span></div>'
            : '';

        return '<div class="alert alert-warning liddie-message liddie-notice liddie-partial" role="status">'
            . '<p class="liddie-partial-text">' . self::e($view->notice ?? '') . '</p>'
            . self::figures($view->figures)
            . '<div class="liddie-partial-pay">' . $coin
            . '<div class="liddie-actions"><a class="btn btn-primary liddie-continue" rel="noopener noreferrer" href="' . self::e($url) . '">' . self::e(Text::checkout('continue')) . '</a></div>'
            . '</div></div>'
            . '<p class="liddie-hint">' . self::e(Text::checkout('network_fee')) . '</p>';
    }

    /**
     * The partial-payment figures as a small label/value list ("Received", "Remaining"),
     * the way the other Liddie plugins show them.
     *
     * @param list<array{0: string, 1: string}> $rows
     */
    private static function figures(array $rows): string
    {
        if ($rows === []) {
            return '';
        }
        $html = '<dl class="liddie-figures">';
        foreach ($rows as [$label, $value]) {
            $html .= '<div><dt>' . self::e($label) . '</dt><dd>' . self::e($value) . '</dd></div>';
        }

        return $html . '</dl>';
    }

    private static function style(): string
    {
        return '<style>'
            // FOSSBilling's payment page puts its own card header ("Processing Payment...", "Thank
            // you for your patience.") above every gateway's HTML, and offers no adapter setting
            // for it. On the card that holds this box only, the header is hidden so the Liddie
            // title ("Pay with crypto") heads the page. Browsers without :has() keep the header.
            . '.card:has(>.card-body>.liddie-checkout)>.card-header{display:none}'
            . '.liddie-checkout{max-width:880px}'
            // The client theme (huraga) pins a "Top" link (a.position-fixed.btn[href="#top"]) to
            // the bottom-right corner of the viewport. Where the card fills the width (phones and
            // tablets) it covers the coin list and the network-fee sentence before the payer
            // scrolls, so it is hidden there. This style is emitted only with the Liddie card,
            // so no other page of the theme changes, and the theme files are not edited.
            . '@media (max-width:991.98px){a.position-fixed.btn[href=\'#top\']{display:none!important}}'
            . '.liddie-head{display:flex;align-items:center;gap:.75rem;margin-bottom:1rem}'
            . '.liddie-head-title{font-size:1.25rem;font-weight:600;margin:0;border-left:1px solid var(--bs-border-color,#dee2e6);padding-left:.75rem}'
            . '.liddie-logo-dark{display:none}'
            . '[data-bs-theme=dark] .liddie-logo-light{display:none}[data-bs-theme=dark] .liddie-logo-dark{display:inline}'
            . '.liddie-total{display:flex;justify-content:space-between;align-items:baseline;padding:.75rem 1rem;border:1px solid var(--bs-border-color,#dee2e6);border-radius:var(--bs-border-radius,.375rem);margin-bottom:1rem}'
            . '.liddie-total strong{font-size:1.15rem}'
            . '.liddie-test-mode{display:inline-block;margin:0 0 1rem;padding:.25rem .6rem;font-size:.85rem;font-weight:600;border:1px solid var(--bs-warning-border-subtle,#ffe69c);border-radius:var(--bs-border-radius,.375rem);color:var(--bs-warning-text-emphasis,#664d03);background-color:var(--bs-warning-bg-subtle,#fff3cd)}'
            . '.liddie-intro{margin-bottom:.75rem}'
            . '.liddie-status-label{display:block;margin-bottom:.25rem}'
            . '.liddie-figures{margin:.6rem 0 0;display:grid;gap:.2rem}'
            . '.liddie-figures>div{display:flex;flex-wrap:wrap;justify-content:space-between;gap:0 1rem}'
            . '.liddie-figures dt{font-weight:400;margin:0}'
            . '.liddie-figures dd{font-weight:600;margin:0;overflow-wrap:anywhere;font-variant-numeric:tabular-nums}'
            . '.liddie-message.alert-warning{color:var(--bs-warning-text-emphasis,#664d03);background-color:var(--bs-warning-bg-subtle,#fff3cd);border-color:var(--bs-warning-border-subtle,#ffe69c)}'
            . '.liddie-message.alert-danger{color:var(--bs-danger-text-emphasis,#58151c);background-color:var(--bs-danger-bg-subtle,#f8d7da);border-color:var(--bs-danger-border-subtle,#f1aeb5)}'
            . '.liddie-picker fieldset{border:0;padding:0;margin:0;min-width:0}'
            . '.liddie-sr{position:absolute!important;width:1px!important;height:1px!important;padding:0!important;margin:-1px!important;overflow:hidden!important;clip:rect(0,0,0,0)!important;white-space:nowrap!important;border:0!important}'
            . '.liddie-coins{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:.5rem;margin-bottom:.75rem}'
            . '.liddie-coin-input{position:absolute;opacity:0;pointer-events:none}'
            . '.liddie-coin{display:flex;align-items:center;gap:.6rem;padding:.6rem .75rem;border:1px solid var(--bs-border-color,#dee2e6);border-radius:var(--bs-border-radius,.375rem);cursor:pointer;background:var(--bs-body-bg,#fff);transition:border-color .15s,box-shadow .15s}'
            . '.liddie-coin:hover{border-color:var(--bs-primary,#0d6efd)}'
            . '.liddie-coin-input:checked+.liddie-coin{border-color:var(--bs-primary,#0d6efd);box-shadow:0 0 0 .2rem rgba(var(--bs-primary-rgb,13,110,253),.2)}'
            . '.liddie-coin-input:focus-visible+.liddie-coin{outline:2px solid var(--bs-primary,#0d6efd);outline-offset:2px}'
            . '.liddie-coin-input:disabled+.liddie-coin{opacity:.6;cursor:not-allowed;background:var(--bs-tertiary-bg,#f8f9fa)}'
            . '.liddie-coin-text{display:flex;flex-direction:column;line-height:1.2;min-width:0}'
            . '.liddie-coin-name{font-weight:600}'
            . '.liddie-coin-min{font-size:.8rem;color:var(--bs-secondary-color,#6c757d)}'
            . '.liddie-coin-min-below{color:var(--bs-body-color,#212529);font-weight:600}'
            . '.liddie-actions{display:flex;flex-wrap:wrap;align-items:center;gap:.5rem}'
            . '@media (max-width:575.98px){.liddie-actions .btn{width:100%}}'
            . '.liddie-switch{display:flex;flex-wrap:wrap;gap:.5rem}'
            . '.liddie-selected{display:flex;align-items:center;gap:.5rem;margin-bottom:.75rem;font-weight:600}'
            . '.liddie-last-confirmed{margin:.6rem 0 0;font-size:.9rem}'
            . '.liddie-partial-text{margin:0}'
            . '.liddie-partial-pay{margin-top:.85rem;padding-top:.75rem;border-top:1px solid var(--bs-warning-border-subtle,#ffe69c)}'
            . '.liddie-partial-pay .liddie-selected{margin-bottom:.6rem}'
            . '.liddie-hint{font-size:.85rem;color:var(--bs-secondary-color,#6c757d);margin-bottom:1rem}'
            . '.liddie-foot{font-size:.8rem;color:var(--bs-secondary-color,#6c757d);margin:1rem 0 0}'
            . '</style>';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
