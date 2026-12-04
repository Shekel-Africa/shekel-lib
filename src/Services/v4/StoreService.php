<?php

namespace Shekel\ShekelLib\Services\v4;

use Shekel\ShekelLib\Services\v3\ShekelBaseService;

class StoreService extends ShekelBaseService
{
    public function __construct()
    {
        parent::__construct('store', 'v4');
    }

    public function getStore(string $id) {
        return $this->handleRequest($this->client->get("/store/$id"));
    }

    /**
     * @param string $id
     * @param array{car: array, assessments?:array, features?: array, uploads?: array, store_car?:array}  $data
     */
    public function addCarToStore(string $id, array $data) {
        return $this->handleRequest($this->client->post("/store/$id/cars/add", $data));
    }

    public function publish(string $id) {
        return $this->handleRequest($this->client->post("/store/$id/publish"));
    }

    /**
     * @param array{car: array, assessments?:array, features?: array,
     *     uploads?: array, price:numeric, currency:string, allowed_clients:array} $data
     */
    public function publishToMarketPlace(array $data) {
        return $this->handleRequest($this->client->post("/marketplace/publish", $data));
    }

    /**
     * @param array{car: array, assessments?: array, features?: array, uploads?: array,
     *     auction?: ?string, starting_price?: numeric|null, selling_price?: numeric|null,
     *     currency?: ?string, listing_type?: ?string, allowed_clients?: array} $data
     */
    public function publishToSourcing(array $data) {
        return $this->handleRequest($this->client->post("/sourcing/publish", $data));
    }

    public function getAuctionOrderById(string $id) {
        return $this->handleRequest($this->client->get("/auction/orders/$id"));
    }

    public function markOrderAsPaid(string $id) {
        return $this->handleRequest($this->client->post("/auction/orders/$id/pay"));
    }
    public function adminMarkOrderAsPaid(string $id) {
        return $this->handleRequest($this->client->post("/admin/auction/orders/$id/pay"));
    }

    public function getMarketplaceOffer(string $offerId)
    {
        return $this->handleRequest($this->client->get("/marketplace/offers/$offerId"));
    }

    public function completeMarketplaceOffer(string $offerId)
    {
        return $this->handleRequest($this->client->post("/admin/marketplace/offers/$offerId/complete"));
    }

    public function cancelMarketplaceOffer(string $offerId)
    {
        return $this->handleRequest($this->client->post("/admin/marketplace/offers/$offerId/cancel"));
    }
}