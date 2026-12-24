<?php

namespace App\Services;

use App\Models\Business;
use App\Models\ShopCustomer;
use App\Models\User;

/**
 * A shop's customer book. The owner adds and edits rows by hand; a review left
 * through the shop's review link and a counter bill with a mobile add the
 * customer automatically. Phones are
 * already normalized (ShopCustomer::normalizePhone) by the time they get here.
 */
class ShopCustomerService
{
    /** @param  array{phone: string, name?: ?string, email?: ?string, city?: ?string}  $data */
    public function create(Business $business, array $data): ShopCustomer
    {
        return $business->shopCustomers()->create([
            'phone' => $data['phone'],
            'name' => $data['name'] ?? null,
            'email' => $data['email'] ?? null,
            'city' => $data['city'] ?? null,
            'source' => 'manual',
            'whatsapp_ok' => (bool) ($data['whatsappOk'] ?? false),
        ]);
    }

    /** @param  array{phone: string, name?: ?string, email?: ?string, city?: ?string}  $data */
    public function update(ShopCustomer $customer, array $data): ShopCustomer
    {
        $customer->update([
            'phone' => $data['phone'],
            'name' => $data['name'] ?? null,
            'email' => $data['email'] ?? null,
            'city' => $data['city'] ?? null,
        ] + (array_key_exists('whatsappOk', $data) ? ['whatsapp_ok' => (bool) $data['whatsappOk']] : []));

        return $customer;
    }

    /**
     * The customer for a mobile number, created on first sight. A name typed on
     * the review form fills a blank name but never overwrites one the owner set.
     */
    public function findOrCreateFromReview(Business $business, string $phone, ?string $name): ShopCustomer
    {
        $customer = $business->shopCustomers()->firstOrCreate(
            ['phone' => $phone],
            ['name' => $name, 'source' => 'review'],
        );

        if ($name !== null && $customer->name === null) {
            $customer->update(['name' => $name]);
        }

        return $customer;
    }

    /**
     * A bill made at the counter with the customer's mobile puts them in the
     * book (source "pos"), so the shop's list grows by itself. A name only
     * fills a blank one; whether they want offers stays as the owner set it.
     */
    public function rememberFromBill(Business $business, ?string $phone, ?string $name): void
    {
        $phone = ShopCustomer::normalizePhone($phone);
        if ($phone === null) {
            return;
        }
        $name = $name !== null && trim($name) !== '' ? mb_substr(trim($name), 0, 80) : null;
        $customer = $business->shopCustomers()->firstOrCreate(['phone' => $phone], ['name' => $name, 'source' => 'pos']);
        if ($name !== null && $customer->name === null) {
            $customer->update(['name' => $name]);
        }
    }

    /**
     * The name for a mobile typed at the counter, when the customer is known:
     * the shop's own book first, then the name on their last bill here, then
     * their Listee account. Null when nobody knows them.
     */
    public function knownName(Business $business, ?string $phone): ?string
    {
        $phone = ShopCustomer::normalizePhone($phone);
        if ($phone === null) {
            return null;
        }

        return $business->shopCustomers()->where('phone', $phone)->value('name')
            ?: $business->orders()->where('delivery_phone', $phone)->whereNotNull('customer_label')->latest('id')->value('customer_label')
            ?: User::query()->where('phone', $phone)->value('name');
    }

    /**
     * Removes the customer from the book. Their reviews stay on the shop's page
     * (the link to this row is nulled), keeping the name they were posted under.
     */
    public function delete(ShopCustomer $customer): void
    {
        $customer->delete();
    }
}
