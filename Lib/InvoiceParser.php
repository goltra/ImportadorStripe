<?php
/*
 * Copyright (c) 2021.
 * Desarrollado desde Goltratec S.L.
 * @author Francisco José García Alonso
 */

namespace FacturaScripts\Plugins\ImportadorStripe\Lib;

use Exception;
use FacturaScripts\Core\Model\Cliente as CoreCliente;
use FacturaScripts\Core\Model\Producto;
use FacturaScripts\Core\Tools;

/**
 * Convierte facturas de Stripe en objetos StripeInvoice.
 */
class InvoiceParser
{
    /**
     * @param \Stripe\Invoice[] $stripeInvoices
     * @return StripeInvoice[]
     * @throws Exception
     */
    public static function parse(array $stripeInvoices, int $skIndex, bool $withLines = true): array
    {
        Logger::log('InvoiceParser::parse');

        $gateway = StripeGateway::byIndex($skIndex);
        $parsedInvoices = [];

        foreach ($stripeInvoices as $stripeInvoice) {
            $customer = $gateway->retrieveCustomer($stripeInvoice->customer);

            if ($customer === null) {
                Logger::log('No se ha podido cargar el cliente de stripe correspondiente a la factura');
                Tools::log('stripe')->error('invoice id error: ' . $skIndex);
                throw new Exception('No se ha podido cargar el cliente de stripe correspondiente a la factura ' . $stripeInvoice->id);
            }

            if ($stripeInvoice->amount_due <= 0) {
                continue;
            }

            if (isset($stripeInvoice->metadata['fs_idFactura']) && $stripeInvoice->metadata['fs_idFactura'] !== '') {
                continue;
            }

            $parsedInvoices[] = self::parseInvoice($stripeInvoice, $customer, $skIndex, $withLines);
        }

        Logger::log('devolvemos las facturas parseadas');

        return $parsedInvoices;
    }

    /**
     * @throws Exception
     */
    private static function parseInvoice($stripeInvoice, $customer, int $skIndex, bool $withLines): StripeInvoice
    {
        Logger::log('Comprobamos si ya se ha pagado la factura o si ya ha sido descargada');

        $invoice = new StripeInvoice();
        $invoice->id = $stripeInvoice->id;
        $invoice->numero = $stripeInvoice->number;
        $invoice->status = $stripeInvoice->status;
        $invoice->customer_id = $stripeInvoice->customer;
        $invoice->customer_email = $stripeInvoice->customer_email;
        $invoice->starting_balance = $stripeInvoice->starting_balance;
        $invoice->fs_idFactura = $stripeInvoice->metadata['fs_idFactura'] ?? null;

        $linkedFsCustomerId = $customer->metadata['fs_idFsCustomer'] ?? null;
        $fsCustomerId = $linkedFsCustomerId ?? StripeSettings::getSetting('codcliente');
        $fsCustomer = new CoreCliente();
        $fsCustomer->load($fsCustomerId);

        // Solo se considera vinculado si el cliente de Stripe tiene el metadato; el cliente por
        // defecto se usa para poder generar la factura, pero no implica un vínculo real.
        $invoice->fs_customerLinked = !empty($linkedFsCustomerId);

        if ($fsCustomerId !== null && $fsCustomer->exists()) {
            $invoice->fs_idFsCustomer = $fsCustomerId;
            $invoice->fs_customerName = $fsCustomer->nombre;
            Logger::log('cliente: ' . $fsCustomer->nombre);
        } else {
            Logger::log('cliente no encontrado en facturascripts');
        }

        $invoice->date = DateHelper::castTime($stripeInvoice->created);
        $invoice->amount = $stripeInvoice->amount_due / 100;

        if (isset($stripeInvoice->lines) && $withLines) {
            Logger::log('Hay lineas en la factura');
            $errors = [];

            foreach ($stripeInvoice->lines->data as $stripeLine) {
                $line = self::parseLine($stripeInvoice, $stripeLine, $fsCustomer, $skIndex, $errors);
                if ($line !== null) {
                    $invoice->lines[] = $line;
                }
            }

            Logger::log('Factura de stripe procesada correctamente');
            Logger::log('Errores: ' . count($errors));

            // el descuento es a nivel de factura
            $invoice->discount = self::calculateDiscount($stripeInvoice);

            if (count($errors) > 0) {
                Logger::log('errors: ' . serialize($errors));
                Tools::log('stripe')->error('invoice id error: ' . $stripeInvoice->id);
                throw new Exception(serialize($errors));
            }
        }

        return $invoice;
    }

    /**
     * @throws Exception
     */
    private static function parseLine($stripeInvoice, $stripeLine, CoreCliente $fsCustomer, int $skIndex, array &$errors): ?array
    {
        $periodStart = $stripeLine->period->start ?? null;
        $periodEnd = $stripeLine->period->end ?? null;
        $fsProductId = '';
        $tax = (object)[
            'codimpuesto' => null,
            'iva' => 0,
            'recargo' => 0,
        ];

        // El iva puede venir a nivel de factura o a nivel de linea. La prioridad es:
        // - Iva en linea
        // - Iva en factura
        // - Iva del artículo de FS
        $vatPercent = $stripeInvoice->tax_percent ?? null;
        $vatPercent = is_array($stripeLine->tax_rates) && count($stripeLine->tax_rates) > 0 && isset($stripeLine->tax_rates[0]['percentage'])
            ? $stripeLine->tax_rates[0]['percentage']
            : $vatPercent;

        if ($vatPercent === null && isset($stripeInvoice->default_tax_rates[0]->percentage)) {
            $vatPercent = $stripeInvoice->default_tax_rates[0]->percentage;
        }

        $vatIncluded = null;
        if (is_array($stripeLine->tax_amounts) && count($stripeLine->tax_amounts) > 0) {
            $vatIncluded = $stripeLine->tax_amounts[0]['inclusive'];
        }

        Logger::log('¿El iva está incluido?: ' . ($vatIncluded ? 'si' : 'no'));

        $priceProduct = $stripeLine->price->product ?? null;
        $pricingProduct = $stripeLine->pricing->price_details->product ?? '';

        if (($priceProduct !== null && $priceProduct !== '') || $pricingProduct !== '') {
            $stripeProductId = is_object($priceProduct) ? $priceProduct->id : ($priceProduct ?: $pricingProduct);
            $fsProductId = StripeProduct::getFsProductIdFromStripe($skIndex, $stripeProductId);

            if (strlen($fsProductId) === 0) {
                Logger::log('El producto de stripe no tiene correlación con el de FS');
                $errors[] = ['message' => 'El producto de stripe no tiene correlación con el de FS', 'data' => $stripeLine->description];
            } else {
                $product = new Producto();
                if (!$product->load($fsProductId)) {
                    Logger::log('El producto FS relacionado con el producto de stripe no existe: ' . $fsProductId);
                    $errors[] = ['message' => 'El producto FS relacionado con el producto de stripe no existe', 'data' => $fsProductId];
                } else {
                    if ($product->getTax() !== null) {
                        $tax = $product->getTax();
                    }

                    if ($vatPercent !== null) {
                        $tax->iva = $vatPercent;
                    }
                }
            }
        } else {
            $errors[] = ['message' => 'No se ha podido cargar el producto desde stripe', 'data' => $stripeLine];
        }

        $unitAmount = self::getLineGrossAmount($stripeLine) / 100;
        $lineDiscountPercent = self::getLineDiscountPercent($stripeLine, $stripeInvoice);
        Logger::log('Precio antes de impuestos ' . $unitAmount);
        Logger::log('Descuento de línea: ' . $lineDiscountPercent . '%');

        if ($tax !== null && $fsCustomer->regimeniva === 'Exento') {
            if (method_exists($tax, 'load')) {
                $tax->load('IVA0');
            }
            Logger::log('Cliente exento de iva');

            if ($vatIncluded === null || $vatIncluded === false) {
                $unitAmount = $unitAmount * (1 + ($vatPercent / 100));
                Logger::log('Le sumamos el iva que viene de stripe: ' . $vatPercent);
            }
        } else {
            Logger::log('El cliente tiene iva');
        }

        if ($tax->iva !== 0 && ($vatIncluded === null || $vatIncluded)) {
            $unitAmount = $unitAmount / (1 + ($tax->iva / 100));
            Logger::log('Le restamos el iva que viene de stripe: ' . $tax->iva);
        }

        $decimals = Tools::settings('default', 'decimals') ?? 0;
        $lineAmount = round($unitAmount * $stripeLine->quantity, $decimals, PHP_ROUND_HALF_UP);
        $unitAmount = round($unitAmount * $stripeLine->quantity, $decimals, PHP_ROUND_HALF_UP);

        Logger::log('precio después de impuestos: ' . $lineAmount);
        Logger::log('unit precio después de impuestos: ' . $unitAmount);

        $description = is_object($priceProduct) && isset($priceProduct->name) ? $priceProduct->name : '';

        return [
            'codimpuesto' => $tax->codimpuesto,
            'iva' => $tax->iva,
            'recargo' => $tax->recargo,
            'unit_amount' => $unitAmount,
            'quantity' => $stripeLine->quantity,
            'dtopor' => $lineDiscountPercent,
            'fs_product_id' => $fsProductId,
            'amount' => $lineAmount,
            'description' => $description,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
        ];
    }

    /**
     * Devuelve el importe bruto de la línea, antes de descuentos.
     *
     * En las API nuevas existe line.subtotal y ya es el bruto. En la 2020-08-27 que fija el
     * plugin no existe, y line.amount viene después de aplicar los descuentos de línea.
     */
    private static function getLineGrossAmount($line): float
    {
        if (isset($line->subtotal)) {
            return (float)$line->subtotal;
        }

        $discountAmount = 0;
        foreach ((array)($line->discount_amounts ?? []) as $discountAmountItem) {
            $discountAmount += (float)$discountAmountItem->amount;
        }

        return (float)$line->amount + $discountAmount;
    }

    /**
     * Devuelve el porcentaje del cupón si viene expandido y es uno solo.
     */
    private static function getExpandedDiscountPercent($discounts): ?float
    {
        $discounts = (array)($discounts ?? []);
        if (count($discounts) !== 1) {
            return null;
        }

        $discount = reset($discounts);
        if (!is_object($discount) || !isset($discount->coupon->percent_off)) {
            return null;
        }

        return (float)$discount->coupon->percent_off;
    }

    private static function getDiscountId($discount): ?string
    {
        if (is_object($discount) && isset($discount->id)) {
            return (string)$discount->id;
        }

        return is_string($discount) ? $discount : null;
    }

    private static function getDiscountIds($discounts): array
    {
        $ids = [];
        foreach ((array)($discounts ?? []) as $discount) {
            $id = self::getDiscountId($discount);
            if ($id !== null && $id !== '') {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private static function getInvoiceDiscountIds($stripeInvoice): array
    {
        if (!is_object($stripeInvoice)) {
            return [];
        }

        $ids = self::getDiscountIds($stripeInvoice->discounts ?? []);
        $discountId = self::getDiscountId($stripeInvoice->discount ?? null);
        if ($discountId !== null && $discountId !== '' && !in_array($discountId, $ids, true)) {
            $ids[] = $discountId;
        }

        return $ids;
    }

    /**
     * Importe de descuento que corresponde a la línea (cupón de producto).
     *
     * line.discount_amounts incluye también la parte asignada a la línea de los descuentos
     * de factura/suscripción, así que hay que clasificar cada importe por el ID de su
     * descuento: los IDs de invoice.discounts son de factura, los de line.discounts de línea.
     */
    private static function getLineDiscountAmount($line, $stripeInvoice = null): float
    {
        $lineDiscountIds = self::getDiscountIds($line->discounts ?? []);
        $invoiceDiscountIds = self::getInvoiceDiscountIds($stripeInvoice);

        $discountAmount = 0;
        foreach ((array)($line->discount_amounts ?? []) as $discountAmountItem) {
            $discountId = self::getDiscountId($discountAmountItem->discount ?? null);
            $isLineDiscount = $discountId !== null
                && in_array($discountId, $lineDiscountIds, true)
                && !in_array($discountId, $invoiceDiscountIds, true);

            // Sin información de origen (ni en línea ni en factura) se mantiene el criterio anterior.
            if ($discountId === null || ($lineDiscountIds === [] && $invoiceDiscountIds === [])) {
                $isLineDiscount = true;
            }

            if ($isLineDiscount) {
                $discountAmount += (float)$discountAmountItem->amount;
            }
        }

        return $discountAmount;
    }

    /**
     * Descuento que corresponde a la línea (cupón de producto).
     */
    private static function getLineDiscountPercent($line, $stripeInvoice = null): float
    {
        $discountAmount = self::getLineDiscountAmount($line, $stripeInvoice);
        if ($discountAmount <= 0) {
            return 0.0;
        }

        $percent = self::getExpandedDiscountPercent($line->discounts ?? []);
        if ($percent !== null) {
            return $percent;
        }

        $gross = self::getLineGrossAmount($line);
        return $gross > 0 ? round($discountAmount / $gross * 100, 2, PHP_ROUND_HALF_UP) : 0.0;
    }

    /**
     * Descuento que corresponde a la factura (cupón de suscripción).
     *
     * total_discount_amounts es el total agregado, así que se le resta la parte que ya se
     * aplica en las líneas para no descontarla dos veces.
     */
    private static function calculateDiscount($stripeInvoice): float
    {
        $totalDiscount = 0;
        foreach ((array)($stripeInvoice->total_discount_amounts ?? []) as $discount) {
            $totalDiscount += (float)$discount->amount;
        }

        if ($totalDiscount <= 0) {
            Logger::log('No hay descuentos en la factura.');
            return 0.0;
        }

        $lineDiscount = 0;
        $grossTotal = 0;
        foreach ($stripeInvoice->lines->data ?? [] as $line) {
            $grossTotal += self::getLineGrossAmount($line);
            $lineDiscount += self::getLineDiscountAmount($line, $stripeInvoice);
        }

        $invoiceDiscount = $totalDiscount - $lineDiscount;
        // El descuento de factura se aplica después de los descuentos de línea.
        $invoiceBase = $grossTotal - $lineDiscount;
        if ($invoiceDiscount <= 0 || $invoiceBase <= 0) {
            return 0.0;
        }

        $percent = self::getExpandedDiscountPercent($stripeInvoice->discounts ?? []);
        if ($percent === null && is_object($stripeInvoice->discount ?? null)) {
            $percent = self::getExpandedDiscountPercent([$stripeInvoice->discount]);
        }
        if ($percent === null) {
            $percent = round($invoiceDiscount / $invoiceBase * 100, 2, PHP_ROUND_HALF_UP);
        }

        Logger::log('Se aplica un descuento de factura de ' . $percent . '%');
        return (float)$percent;
    }
}
