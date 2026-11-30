<?php

/**
 * A payer a person creates on Fees > Gifford Charges for a mnemonic the site has no
 * insurance company for. It is created complete: a claim cannot be built from a company
 * with no address, and its charges are held until it has one.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Payer;

use Cmsvt\OpenEMR\Modules\GiffordCharges\Model\Address;

final readonly class NewPayer
{
    private function __construct(
        private string $mnemonic,
        private string $name,
        private int $insTypeCode,
        private Address $address,
        private string $payerId,
        private int $x12PartnerId,
    ) {
    }

    /**
     * What the form sent, tidied: the zip may carry a dash; the payer ID and the X12 partner
     * are optional (a paper payer has neither).
     */
    public static function fromForm(
        string $mnemonic,
        string $name,
        int $insTypeCode,
        string $street,
        string $city,
        string $state,
        string $zip,
        string $payerId,
        int $x12PartnerId,
    ): self {
        return new self(
            strtoupper(trim($mnemonic)),
            trim($name),
            $insTypeCode,
            new Address(trim($street), '', trim($city), strtoupper(trim($state)), preg_replace('/\D/', '', $zip) ?? ''),
            strtoupper(trim($payerId)),
            max(0, $x12PartnerId),
        );
    }

    /**
     * What the payer still needs before it can be created; [] when it is complete.
     *
     * @return list<string>
     */
    public function missing(): array
    {
        $missing = [];
        if ($this->mnemonic === '' || $this->name === '' || $this->insTypeCode <= 0) {
            $missing[] = 'a name and an insurance type';
        }
        if ($this->address->street === '' || $this->address->city === '') {
            $missing[] = 'a street and a city';
        }
        if (preg_match('/^[A-Z]{2}$/', $this->address->state) !== 1) {
            $missing[] = 'a two-letter state';
        }
        if (!in_array(strlen($this->address->postalCode), [5, 9], true)) {
            $missing[] = 'a zip of 5 or 9 digits';
        }
        if ($this->payerId !== '' && preg_match('/^[A-Z0-9]{2,15}$/', $this->payerId) !== 1) {
            $missing[] = 'a payer ID of 2 to 15 letters and digits, or none';
        }
        if ($this->x12PartnerId > 0 && $this->payerId === '') {
            $missing[] = 'a payer ID for the X12 partner to send to';
        }

        return $missing;
    }

    /**
     * The mapping to create. Only for a payer with nothing missing.
     */
    public function mapping(): PayerMapping
    {
        if ($this->missing() !== []) {
            throw new \LogicException('The payer is not complete');
        }

        return new PayerMapping(
            $this->mnemonic,
            $this->name,
            $this->insTypeCode,
            new ElectronicPayer($this->payerId, $this->x12PartnerId, $this->address),
        );
    }
}
