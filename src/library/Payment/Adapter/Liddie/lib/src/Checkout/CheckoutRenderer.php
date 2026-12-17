<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Checkout;

use LiddieFOSSBilling\I18n\Text;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;

/**
 * Renders the checkout box inside FOSSBilling's payment page (client theme, Bootstrap 5).
 * Every dynamic value is escaped; the only script is the redirect to the Liddie checkout,
 * whose URL the SDK already validated as an HTTPS Liddie checkout link.
 */
final class CheckoutRenderer
{
    /**
     * @param string $assetBaseUrl Public URL of the adapter's assets directory, with a trailing slash.
     * @param string $pickerAction URL of the FOSSBilling payment page for this invoice and gateway.
     */
    public function __construct(
        private readonly string $assetBaseUrl,
        private readonly string $pickerAction,
        private readonly string $invoiceTotal,
        private readonly string $invoiceCurrency,
        private readonly bool $autoRedirect,
    ) {
    }

    public function render(CheckoutView $view): string
    {
        $html = '<div class="liddie-checkout" data-liddie-status="' . self::e($view->kind) . '"'
            . ($view->kind === CheckoutView::REFUSED && $view->reason !== null && preg_match('/^[a-z_]{1,32}$/D', $view->reason) === 1 ? ' data-liddie-reason="' . self::e($view->reason) . '"' : '')
            . '>';
        $html .= self::style();
        $html .= '<div class="liddie-head">'
            . '<img class="liddie-logo liddie-logo-light" src="' . self::e($this->assetBaseUrl . 'liddie.svg') . '" alt="Liddie" height="22">'
            . '<img class="liddie-logo liddie-logo-dark" src="' . self::e($this->assetBaseUrl . 'liddie-dark.svg') . '" alt="Liddie" height="22">'
            . '<span class="liddie-head-title">' . self::e(Text::checkout('title')) . '</span>'
            . '</div>';
        $html .= '<div class="liddie-total"><span>' . self::e(Text::checkout('invoice_total')) . '</span><strong>'
            . self::e($this->invoiceTotal . ' ' . $this->invoiceCurrency) . '</strong></div>';

        if ($view->message !== null) {
            $html .= '<div class="alert alert-' . self::e($view->tone ?? 'info') . ' liddie-message" role="' . ($view->kind === CheckoutView::REFUSED ? 'alert' : 'status') . '">'
                . self::e($view->message) . '</div>';
        }

        $html .= match ($view->kind) {
            CheckoutView::CHOOSE => $this->picker($view, Text::checkout('intro')),
            CheckoutView::REFUSED => \count($view->coins) > 1 ? $this->picker($view, Text::checkout('other_currency')) : '',
            CheckoutView::REDIRECT => $this->redirect($view),
            CheckoutView::CONFIRM_SWITCH => $this->confirmSwitch($view),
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
        foreach ($view->coins as $index => $ticker) {
            $coin = CoinCatalogue::COINS[$ticker] ?? null;
            if ($coin === null) {
                continue;
            }
            $id = 'liddie-coin-' . strtolower($ticker);
            $checked = $view->selected === null ? $index === 0 && $view->kind === CheckoutView::CHOOSE : $view->selected === $ticker;
            $disabled = $view->kind === CheckoutView::REFUSED && $view->selected === $ticker;
            $html .= '<input class="liddie-coin-input" type="radio" name="currency" id="' . self::e($id) . '" value="' . self::e($ticker) . '"'
                . ($checked && !$disabled ? ' checked' : '') . ($disabled ? ' disabled' : '') . '>'
                . '<label class="liddie-coin" for="' . self::e($id) . '">'
                . '<img src="' . self::e($this->assetBaseUrl . 'coins/' . $coin['icon'] . '.svg') . '" alt="" width="28" height="28">'
                . '<span class="liddie-coin-text"><span class="liddie-coin-name">' . self::e(CoinCatalogue::symbol($ticker)) . ' <span class="liddie-coin-full">' . self::e($coin['name']) . '</span></span>'
                . '<span class="liddie-coin-network">' . self::e($coin['network']) . '</span></span>'
                . '</label>';
        }
        $html .= '</div></fieldset>'
            . '<p class="liddie-hint">' . self::e(Text::checkout('network_fee')) . '</p>'
            . '<button type="submit" class="btn btn-primary liddie-continue">' . self::e(Text::checkout('continue')) . '</button>'
            . '</form>';

        return $html;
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
        $html = '<p class="liddie-intro">' . self::e($view->resumed ? Text::checkout('resume') : (\count($view->coins) === 0 ? Text::checkout('intro_hosted') : Text::checkout('redirecting'))) . '</p>';
        if ($view->selected !== null && isset(CoinCatalogue::COINS[$view->selected])) {
            $coin = CoinCatalogue::COINS[$view->selected];
            $html .= '<div class="liddie-selected"><img src="' . self::e($this->assetBaseUrl . 'coins/' . $coin['icon'] . '.svg') . '" alt="" width="24" height="24">'
                . '<span>' . self::e(CoinCatalogue::symbol($view->selected) . ' ' . $coin['name'] . ' (' . $coin['network'] . ')') . '</span></div>';
        }
        $html .= '<p class="liddie-hint">' . self::e(Text::checkout('network_fee')) . '</p>'
            . '<a class="btn btn-primary liddie-continue" rel="noopener noreferrer" href="' . self::e($url) . '">' . self::e(Text::checkout('continue')) . '</a>';
        if ($view->coins !== [] && \count($view->coins) > 1 && !$view->resumed) {
            $html .= ' <a class="btn btn-link liddie-change" href="' . self::e($this->pickerAction) . '">' . self::e(Text::checkout('other_currency')) . '</a>';
        }
        if ($this->autoRedirect && !$view->resumed) {
            $json = json_encode($url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $html .= '<script>window.setTimeout(function () { window.location.assign(' . $json . '); }, 600);</script>';
        }

        return $html;
    }

    private static function style(): string
    {
        return '<style>'
            . '.liddie-checkout{max-width:560px}'
            . '.liddie-head{display:flex;align-items:center;gap:.75rem;margin-bottom:1rem}'
            . '.liddie-head-title{color:var(--bs-secondary-color,#6c757d);font-size:.95rem;border-left:1px solid var(--bs-border-color,#dee2e6);padding-left:.75rem}'
            . '.liddie-logo-dark{display:none}'
            . '[data-bs-theme=dark] .liddie-logo-light{display:none}[data-bs-theme=dark] .liddie-logo-dark{display:inline}'
            . '.liddie-total{display:flex;justify-content:space-between;align-items:baseline;padding:.75rem 1rem;border:1px solid var(--bs-border-color,#dee2e6);border-radius:var(--bs-border-radius,.375rem);margin-bottom:1rem}'
            . '.liddie-total strong{font-size:1.15rem}'
            . '.liddie-intro{margin-bottom:.75rem}'
            . '.liddie-message.alert-warning{color:var(--bs-warning-text-emphasis,#664d03);background-color:var(--bs-warning-bg-subtle,#fff3cd);border-color:var(--bs-warning-border-subtle,#ffe69c)}'
            . '.liddie-message.alert-danger{color:var(--bs-danger-text-emphasis,#58151c);background-color:var(--bs-danger-bg-subtle,#f8d7da);border-color:var(--bs-danger-border-subtle,#f1aeb5)}'
            . '.liddie-picker fieldset{border:0;padding:0;margin:0;min-width:0}'
            . '.liddie-sr{position:absolute!important;width:1px!important;height:1px!important;padding:0!important;margin:-1px!important;overflow:hidden!important;clip:rect(0,0,0,0)!important;white-space:nowrap!important;border:0!important}'
            . '.liddie-coins{display:grid;grid-template-columns:repeat(auto-fill,minmax(160px,1fr));gap:.5rem;margin-bottom:.75rem}'
            . '.liddie-coin-input{position:absolute;opacity:0;pointer-events:none}'
            . '.liddie-coin{display:flex;align-items:center;gap:.6rem;padding:.6rem .75rem;border:1px solid var(--bs-border-color,#dee2e6);border-radius:var(--bs-border-radius,.375rem);cursor:pointer;background:var(--bs-body-bg,#fff);transition:border-color .15s,box-shadow .15s}'
            . '.liddie-coin:hover{border-color:var(--bs-primary,#0d6efd)}'
            . '.liddie-coin-input:checked+.liddie-coin{border-color:var(--bs-primary,#0d6efd);box-shadow:0 0 0 .2rem rgba(var(--bs-primary-rgb,13,110,253),.2)}'
            . '.liddie-coin-input:focus-visible+.liddie-coin{outline:2px solid var(--bs-primary,#0d6efd);outline-offset:2px}'
            . '.liddie-coin-input:disabled+.liddie-coin{opacity:.45;cursor:not-allowed}'
            . '.liddie-coin-text{display:flex;flex-direction:column;line-height:1.2;min-width:0}'
            . '.liddie-coin-name{font-weight:600}'
            . '.liddie-coin-full{font-weight:400;color:var(--bs-secondary-color,#6c757d)}'
            . '.liddie-coin-network{font-size:.8rem;color:var(--bs-secondary-color,#6c757d)}'
            . '.liddie-switch{display:flex;flex-wrap:wrap;gap:.5rem}'
            . '.liddie-selected{display:flex;align-items:center;gap:.5rem;margin-bottom:.75rem;font-weight:600}'
            . '.liddie-hint{font-size:.85rem;color:var(--bs-secondary-color,#6c757d);margin-bottom:1rem}'
            . '.liddie-foot{font-size:.8rem;color:var(--bs-secondary-color,#6c757d);margin:1rem 0 0}'
            . '</style>';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
