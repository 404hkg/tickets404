<?php

namespace HiEvents\DomainObjects;

class EventSettingDomainObject extends Generated\EventSettingDomainObjectAbstract
{
    protected ?string $fps_proxy_type = null;

    protected ?string $fps_proxy_value = null;

    protected ?string $fps_payee_name = null;

    protected bool $fps_qr_enabled = false;

    protected ?string $payme_qr_image_url = null;

    protected ?string $payme_paylink_url = null;

    protected ?string $payme_display_name = null;

    protected ?string $payme_instructions = null;

    protected int $offline_payment_hold_hours = 24;

    protected int $offline_payment_reupload_hours = 12;

    protected ?string $offline_payment_help_note = null;

    public function setFpsProxyType(?string $value): self
    {
        $this->fps_proxy_type = $value;

        return $this;
    }

    public function getFpsProxyType(): ?string
    {
        return $this->fps_proxy_type;
    }

    public function setFpsProxyValue(?string $value): self
    {
        $this->fps_proxy_value = $value;

        return $this;
    }

    public function getFpsProxyValue(): ?string
    {
        return $this->fps_proxy_value;
    }

    public function setFpsPayeeName(?string $value): self
    {
        $this->fps_payee_name = $value;

        return $this;
    }

    public function getFpsPayeeName(): ?string
    {
        return $this->fps_payee_name;
    }

    public function setFpsQrEnabled(bool $value): self
    {
        $this->fps_qr_enabled = $value;

        return $this;
    }

    public function getFpsQrEnabled(): bool
    {
        return $this->fps_qr_enabled;
    }

    public function setPaymeQrImageUrl(?string $value): self
    {
        $this->payme_qr_image_url = $value;

        return $this;
    }

    public function getPaymeQrImageUrl(): ?string
    {
        return $this->payme_qr_image_url;
    }

    public function setPaymePaylinkUrl(?string $value): self
    {
        $this->payme_paylink_url = $value;

        return $this;
    }

    public function getPaymePaylinkUrl(): ?string
    {
        return $this->payme_paylink_url;
    }

    public function setPaymeDisplayName(?string $value): self
    {
        $this->payme_display_name = $value;

        return $this;
    }

    public function getPaymeDisplayName(): ?string
    {
        return $this->payme_display_name;
    }

    public function setPaymeInstructions(?string $value): self
    {
        $this->payme_instructions = $value;

        return $this;
    }

    public function getPaymeInstructions(): ?string
    {
        return $this->payme_instructions;
    }

    public function setOfflinePaymentHoldHours(int $value): self
    {
        $this->offline_payment_hold_hours = $value;

        return $this;
    }

    public function getOfflinePaymentHoldHours(): int
    {
        return $this->offline_payment_hold_hours;
    }

    public function setOfflinePaymentReuploadHours(int $value): self
    {
        $this->offline_payment_reupload_hours = $value;

        return $this;
    }

    public function getOfflinePaymentReuploadHours(): int
    {
        return $this->offline_payment_reupload_hours;
    }

    public function setOfflinePaymentHelpNote(?string $value): self
    {
        $this->offline_payment_help_note = $value;

        return $this;
    }

    public function getOfflinePaymentHelpNote(): ?string
    {
        return $this->offline_payment_help_note;
    }

    /**
     * @todo This should not be here.
     */
    public function getGetEmailFooterHtml(): string
    {
        if ($this->getEmailFooterMessage() === null) {
            return '';
        }

        return <<<HTML
<div style="color: #888; margin-top: 30px; margin-bottom: 30px; font-size: .9em;">
    {$this->getEmailFooterMessage()}
</div>
HTML;
    }
}
