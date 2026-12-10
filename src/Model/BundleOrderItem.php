<?php

declare(strict_types=1);

namespace SilverShop\ProductBundles\Model;

use SilverShop\Model\Product\OrderItem as ProductOrderItem;
use SilverShop\ProductBundles\Page\BundleProduct;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Model\List\SS_List;
use SilverStripe\ORM\DataObject;

/**
 * The order item for a {@link BundleProduct}. On top of a normal product line it records which selectable
 * items the customer chose — optional extras and mix-and-match choice-group picks — as a sorted,
 * comma-separated list of {@link BundleItem} IDs, so that:
 *
 *  - different selections are distinct cart lines (`required_fields` → cart matching),
 *  - the unit price includes the chosen items, and
 *  - stock is decremented/restored for the required items plus the chosen items.
 *
 * When the order is placed it also records what was in the bundle, with names and quantities, so the order keeps
 * saying what was sold after the shop changes the bundle or deletes one of its products. {@see SubTitle()} shows that
 * under the line wherever core and other modules print a line's subtitle.
 *
 * @property string $SelectedItemIDs
 * @property string|null $PlacedContents
 */
class BundleOrderItem extends ProductOrderItem
{
    private static string $table_name = 'SilverShop_BundleOrderItem';

    /**
     * @var array<string, string>
     */
    private static array $db = [
        'SelectedItemIDs' => 'Varchar(255)',
        // JSON, written when the order is placed: see contentsNow(). NULL on an order from before this was recorded.
        'PlacedContents' => 'Text',
    ];

    /**
     * @var array<string, string>
     */
    private static array $casting = [
        // Names of products: templates have to escape them.
        'SubTitle' => 'Text',
    ];

    /**
     * Distinct selections are distinct cart lines (read by ShoppingCart::findLineItem via
     * `BundleOrderItem::config()->required_fields`). Stored NULL when empty so plain bundles still merge.
     *
     * @var array<string>
     */
    private static array $required_fields = [
        'SelectedItemIDs',
    ];

    /**
     * @var array<string, list<array<string, mixed>>> what contentsNow() said, by bundle and selection
     */
    private array $inCart = [];

    /**
     * Accept an array or a string; store a sorted, comma-separated list of unique integer IDs (or NULL when
     * empty), so two identical selections always compare equal regardless of order.
     *
     * @param array<int|string>|string|null $value
     */
    public function setSelectedItemIDs($value): void
    {
        $ids = is_array($value) ? $value : explode(',', (string) $value);
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        sort($ids);
        $this->setField('SelectedItemIDs', $ids === [] ? null : implode(',', $ids));
    }

    /**
     * @return array<int>
     */
    public function SelectedIDs(): array
    {
        $raw = (string) $this->getField('SelectedItemIDs');
        if ($raw === '') {
            return [];
        }

        return array_values(array_filter(array_map('intval', explode(',', $raw))));
    }

    /**
     * The bundle this line is for, read by its current (draft) record. Fulfilment and selection use the
     * current bundle configuration, and this resolves in every context — unlike the versioned
     * {@see Product()} lookup, which is null for an unpublished bundle mid-placement.
     */
    private function bundleRecord(): ?BundleProduct
    {
        return $this->ProductID ? BundleProduct::get()->byID($this->ProductID) : null;
    }

    /**
     * The chosen selectable items (optional extras and choice-group picks) that belong to this bundle;
     * stray or foreign IDs are ignored.
     */
    public function SelectedItems(): SS_List
    {
        $ids = $this->SelectedIDs();
        $bundle = $this->bundleRecord();
        if ($ids === [] || !$bundle instanceof BundleProduct) {
            return ArrayList::create();
        }

        return $bundle->SelectableItems()->filter('ID', $ids);
    }

    /**
     * Required items (always) plus the chosen selectable items — what this line prices and fulfils.
     */
    public function FulfilmentItems(): SS_List
    {
        $list = ArrayList::create();
        $bundle = $this->bundleRecord();
        if (!$bundle instanceof BundleProduct) {
            return $list;
        }

        foreach ($bundle->RequiredItems() as $item) {
            $list->push($item);
        }
        foreach ($this->SelectedItems() as $item) {
            $list->push($item);
        }

        return $list;
    }

    /**
     * The contents of this line, for people: what the customer chose first (that is what tells two lines of the same
     * bundle apart), then what is always in it. Each has Title, Quantity (in one bundle), SKU and IsChosen.
     *
     * In the cart this is the bundle as it is now. A placed order has what was recorded then. An order from before
     * that was recorded only has the IDs of the choices: those that are still there unchanged, and nothing else,
     * because the rest of the bundle may have been different.
     *
     * @return ArrayList<ArrayData>
     */
    public function LineContents(): ArrayList
    {
        $contents = match (true) {
            // Templates ask twice: whether there is something, and what.
            !$this->isPlaced() => $this->inCart[$this->ProductID . ':' . $this->SelectedItemIDs]
                ??= $this->contentsNow(),
            $this->hasRecord() => (array) json_decode((string) $this->getField('PlacedContents'), true),
            default => array_map(
                fn (BundleItem $item): array => $this->describe($item, true),
                $this->unchangedSelectedItems()
            ),
        };

        $list = ArrayList::create();
        foreach ($contents as $part) {
            $list->push(ArrayData::create([
                'Title' => (string) ($part['title'] ?? ''),
                'Quantity' => max(1, (int) ($part['quantity'] ?? 1)),
                'SKU' => (string) ($part['sku'] ?? ''),
                'IsChosen' => (bool) ($part['chosen'] ?? false),
            ]));
        }

        return $list;
    }

    /**
     * {@see LineContents()} in one line of plain text, under the name core and other modules print below a line:
     * "Cushion (Colour:Green) + 2 × Candle + Reading chair". With more than one bundle it says that this is per bundle,
     * so nobody packs two candles for two bundles.
     */
    public function SubTitle(): string
    {
        $names = [];
        foreach ($this->LineContents() as $part) {
            $names[] = ($part->Quantity > 1 ? $part->Quantity . ' × ' : '') . $part->Title;
        }
        // Not a comma: that is in the names of products too.
        $contents = implode(' + ', $names);

        if ($this->isPlaced() && !$this->hasRecord()) {
            $subTitle = $this->describeOldChoices($contents, count($this->SelectedIDs()) - count($names));
        } elseif ($contents !== '' && (int) $this->Quantity > 1) {
            $subTitle = _t(self::class . '.PerBundle', 'Per bundle: {contents}', ['contents' => $contents]);
        } else {
            $subTitle = $contents;
        }
        $this->extend('updateSubTitle', $subTitle);

        return $subTitle;
    }

    /**
     * Record the contents, in the language of the order. Core writes the line right after this.
     */
    public function onPlacement(): void
    {
        $this->setField('PlacedContents', (string) json_encode(
            $this->contentsNow(),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        ));

        parent::onPlacement();
    }

    /**
     * Unit price = the bundle's base selling price (required items) plus each chosen selectable item.
     * Recomputed from the buyable only while the order is a cart, mirroring the core OrderItem.
     */
    public function UnitPrice()
    {
        $order = $this->Order();
        if ($order && $order->exists() && $order->IsCart()) {
            $buyable = $this->Buyable() ?: $this->bundleRecord();
            $price = $buyable ? $buyable->sellingPrice() : $this->UnitPrice;

            foreach ($this->SelectedItems() as $item) {
                $price += $item->getSubTotal();
            }

            $this->extend('updateUnitPrice', $price);

            return $this->UnitPrice = $price;
        }

        return $this->UnitPrice;
    }

    /**
     * Carry the selection into the cart add/remove/quantity links so they target the right line. Without a selection
     * it is NULL, as in the database: the links of a plain bundle wouldn't find their line with an empty string.
     *
     * @return array<string, mixed>
     */
    public function uniquedata(): array
    {
        $data = parent::uniquedata();
        $data['SelectedItemIDs'] = $this->getField('SelectedItemIDs') ?: null;

        return $data;
    }

    private function isPlaced(): bool
    {
        $order = $this->Order();

        return $order && $order->exists() && !$order->IsCart();
    }

    private function hasRecord(): bool
    {
        return (string) $this->getField('PlacedContents') !== '';
    }

    /**
     * @return list<array{title: string, quantity: int, sku: string, chosen: bool, product: int, variation: int}>
     */
    private function contentsNow(): array
    {
        $contents = [];
        foreach ($this->SelectedItems() as $item) {
            $contents[] = $this->describe($item, true);
        }
        /** @var BundleItem $item */
        foreach ($this->bundleRecord()?->RequiredItems() ?? [] as $item) {
            $contents[] = $this->describe($item, false);
        }

        // Without a title the product is gone.
        return array_values(array_filter($contents, static fn (array $part): bool => $part['title'] !== ''));
    }

    /**
     * @return array{title: string, quantity: int, sku: string, chosen: bool, product: int, variation: int}
     */
    private function describe(BundleItem $item, bool $isChosen): array
    {
        $buyable = $item->Buyable();

        return [
            'title' => trim((string) preg_replace('/\s+/u', ' ', $item->getBuyableTitle())),
            'quantity' => max(1, (int) $item->Quantity),
            'sku' => $buyable instanceof DataObject ? (string) $buyable->getField('InternalItemID') : '',
            'chosen' => $isChosen,
            'product' => (int) $item->ProductID,
            'variation' => (int) $item->VariationID,
        ];
    }

    /**
     * The choices of an order without a record that still are what the customer chose: an item that was changed after
     * the order may be another product by now.
     *
     * @return list<BundleItem>
     */
    private function unchangedSelectedItems(): array
    {
        $order = $this->Order();
        $placed = strtotime((string) ($order->Placed ?: $order->Created));
        $items = [];
        foreach ($this->SelectedItems() as $item) {
            if ($item->getBuyableTitle() !== '' && strtotime((string) $item->LastEdited) <= $placed) {
                $items[] = $item;
            }
        }

        return $items;
    }

    private function describeOldChoices(string $contents, int $unknown): string
    {
        return implode('. ', array_filter([
            $contents === '' ? '' : _t(self::class . '.Chosen', 'Chosen: {contents}', ['contents' => $contents]),
            $unknown < 1 ? '' : _t(
                self::class . '.NoLongerKnown',
                'Choices no longer known: {count}',
                ['count' => $unknown]
            ),
        ]));
    }
}
