<?php

declare(strict_types=1);

namespace PayCrypto\Client;

final class PaymentOption
{
    /**
     * @param array{cryptocurrency: string, network: string, network_label: string, icon_url: string, network_icon_url: string} $data
     */
    public function __construct(private array $data)
    {
    }

    public function getCryptocurrency(): string
    {
        return $this->data['cryptocurrency'];
    }

    public function getNetwork(): string
    {
        return $this->data['network'];
    }

    public function getNetworkLabel(): string
    {
        return $this->data['network_label'];
    }

    public function getIconUrl(): string
    {
        return $this->data['icon_url'];
    }

    public function getNetworkIconUrl(): string
    {
        return $this->data['network_icon_url'];
    }

    public function toArray(): array
    {
        return $this->data;
    }
}
