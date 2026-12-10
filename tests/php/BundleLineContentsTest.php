<?php

declare(strict_types=1);

namespace SilverShop\ProductBundles\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use SilverShop\Cart\ShoppingCart;
use SilverShop\Checkout\OrderProcessor;
use SilverShop\Model\Order;
use SilverShop\Model\Variation\AttributeType;
use SilverShop\Model\Variation\AttributeValue;
use SilverShop\Model\Variation\Variation;
use SilverShop\Page\CartPage;
use SilverShop\Page\Product;
use SilverShop\ProductBundles\Model\BundleItem;
use SilverShop\ProductBundles\Model\BundleOrderItem;
use SilverShop\ProductBundles\Page\BundleProduct;
use SilverStripe\Control\Email\Email;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\i18n\i18n;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\SecurityToken;
use Symfony\Component\Yaml\Yaml;

/**
 * What a bundle line says it contains: in the cart, on the order, in the emails and in the CMS, also after the shop
 * changed the bundle.
 */
class BundleLineContentsTest extends FunctionalTest
{
    protected static $fixture_file = 'fixtures/bundles.yml';

    protected function setUp(): void
    {
        parent::setUp();
        i18n::set_locale('en_US');
        $this->autoFollowRedirection = false;
        SecurityToken::disable();
        Config::modify()->set(Email::class, 'admin_email', 'shop@example.com');
        ShoppingCart::singleton()->clear();
        foreach ([...Product::get(), CartPage::create(['Title' => 'Cart', 'URLSegment' => 'cart'])] as $page) {
            $page->write();
            $page->publishRecursive();
        }
    }

    protected function tearDown(): void
    {
        SecurityToken::enable();
        DBDatetime::clear_mock_now();
        parent::tearDown();
    }

    public function testLineNamesTheChoicesAndThenTheFixedContents(): void
    {
        $this->assertSame('Component C + 2 × Component A + Component B', $this->line()->SubTitle());
        $this->assertSame('2 × Component A + Component B', $this->line([])->SubTitle());
    }

    public function testMoreThanOneBundleSaysItIsPerBundle(): void
    {
        $line = $this->line();
        $line->Quantity = 3;

        $this->assertSame('Per bundle: Component C + 2 × Component A + Component B', $line->SubTitle());
    }

    public function testVariationIsNamedWithItsProduct(): void
    {
        $item = $this->item('item_c');
        $item->VariationID = $this->variation($item->Product(), 'Medium')->ID;
        $item->write();

        $this->assertSame('Component C (Size:Medium)', $item->getBuyableTitle());
        $this->assertStringStartsWith('Component C (Size:Medium) + 2 × ', $this->line()->SubTitle());

        // Two sizes of one product in the module's own list of what there is to choose.
        $choice = $this->item('choice_item_x');
        $choice->VariationID = $this->variation($choice->Product(), 'Large')->ID;
        $choice->write();
        $html = (string) $choice->Bundle()->renderWith(
            ['type' => 'Includes', 'SilverShop\\ProductBundles\\BundleContents']
        );
        $this->assertStringContainsString('>Choice X (Size:Large)</a>', $html);
    }

    public function testPlacedOrderKeepsWhatWasSold(): void
    {
        $line = $this->place($this->line());
        $sold = 'Component C + 2 × Component A + Component B';
        $this->assertSame($sold, $line->SubTitle());

        // Everything the shop can do afterwards: rename, change, replace, add and delete.
        $this->rename('component_a', 'Renamed');
        $this->item('item_a')->update(['Quantity' => 9])->write();
        $this->item('item_b')->update(['ProductID' => $this->idFromFixture(Product::class, 'choice_x')])->write();
        BundleItem::create([
            'BundleID' => $line->ProductID,
            'ProductID' => $this->idFromFixture(Product::class, 'choice_y'),
            'Quantity' => 1,
        ])->write();
        $this->item('item_c')->delete();
        $this->objFromFixture(Product::class, 'component_c')->doArchive();
        $this->assertSame($sold, $this->reload($line)->SubTitle());
        $this->assertSame(
            [['Component C', 1, true], ['Component A', 2, false], ['Component B', 1, false]],
            $this->contents($this->reload($line))
        );

        $this->objFromFixture(BundleProduct::class, 'bundle')->doArchive();
        $this->assertSame($sold, $this->reload($line)->SubTitle());
    }

    public function testRecordHasWhatIsNeededToPack(): void
    {
        $product = $this->objFromFixture(Product::class, 'component_c');
        $product->InternalItemID = 'SKU-C';
        $product->write();
        $product->publishRecursive();

        $record = json_decode((string) $this->place($this->line())->PlacedContents, true);
        $this->assertSame(
            ['title' => 'Component C', 'quantity' => 1, 'sku' => 'SKU-C', 'chosen' => true, 'product' => $product->ID,
                'variation' => 0],
            $record[0]
        );
    }

    public function testCartFollowsTheShop(): void
    {
        $line = $this->line();
        $this->rename('component_c', 'New name');

        $this->assertStringStartsWith('New name + ', $this->reload($line)->SubTitle());
        $this->assertNull($this->reload($line)->PlacedContents);
    }

    /**
     * Orders from before the contents were recorded.
     */
    public function testOldOrderShowsOnlyWhatCanStillBeFound(): void
    {
        $bundle = $this->objFromFixture(BundleProduct::class, 'choice_bundle');
        DBDatetime::set_mock_now('2026-01-01 12:00:00');
        $ids = [];
        foreach (['choice_item_x', 'choice_item_y', 'choice_item_z'] as $name) {
            $item = $this->item($name);
            $item->write(false, false, true);
            $ids[] = $item->ID;
        }
        DBDatetime::set_mock_now('2026-01-02 12:00:00');
        $line = $this->withoutRecord($this->place($this->line($ids, $bundle)));
        DBDatetime::set_mock_now('2026-01-03 12:00:00');
        // Not what was in the bundle then.
        $this->item('item_a')->duplicate(false)->update(['BundleID' => $bundle->ID])->write();

        $this->assertSame('Chosen: Choice X + Choice Y + Choice Z', $this->reload($line)->SubTitle());

        // One is another product now, one is gone.
        $this->item('choice_item_y')
            ->update(['ProductID' => $this->idFromFixture(Product::class, 'component_a')])
            ->write();
        $this->item('choice_item_z')->delete();
        $this->assertSame('Chosen: Choice X. Choices no longer known: 2', $this->reload($line)->SubTitle());

        $this->item('choice_item_x')->delete();
        $this->assertSame('Choices no longer known: 3', $this->reload($line)->SubTitle());
        $this->assertSame([], $this->contents($this->reload($line)));
    }

    public function testOldOrderWithoutChoicesSaysNothing(): void
    {
        $line = $this->withoutRecord($this->place($this->line([])));

        $this->assertSame('', $this->reload($line)->SubTitle());
    }

    public function testItIsInTheEmailsAndTheCMS(): void
    {
        $this->rename('component_c', 'Tea & <b>co</b>');
        Config::modify()->set(OrderProcessor::class, 'send_confirmation', true);
        $order = $this->place($this->line())->Order();

        $email = $this->findEmail('customer@example.com');
        $this->assertNotNull($email);
        $escaped = 'Tea &amp; &lt;b&gt;co&lt;/b&gt; + 2 × Component A + Component B';
        $this->assertStringContainsString($escaped, $email['HtmlContent']);
        $this->assertStringContainsString(
            '(Tea & <b>co</b> + 2 × Component A + Component B)',
            $email['PlainContent']
        );

        $cms = (string) $order->renderWith('SilverShop\\Admin\\OrderAdmin_Content');
        $this->assertStringContainsString($escaped, $cms);
        $this->assertStringNotContainsString('<b>co</b>', $cms . $email['HtmlContent']);
    }

    public function testCartSummaryOfAPlacedOrderIsTheRecord(): void
    {
        $line = $this->place($this->line());
        $this->rename('component_c', 'Renamed');

        $html = (string) $this->reload($line)->renderWith(
            ['type' => 'Includes', 'SilverShop\\ProductBundles\\BundleCartSummary']
        );
        $this->assertStringContainsString('Component C', $html);
        $this->assertStringNotContainsString('Renamed', $html);
    }

    /**
     * @param list<string> $choices
     */
    #[TestWith([[]], 'without choices')]
    #[TestWith([['item_c']], 'with a choice')]
    public function testLinksOfALineFindThatLine(array $choices): void
    {
        $line = $this->line(array_map(fn (string $name): int => $this->item($name)->ID, $choices));

        $this->get($line->addLink());
        $this->assertSame([2], $this->quantities());
        $this->get($line->setQuantityLink() . '&quantity=5');
        $this->assertSame([5], $this->quantities());
        $this->get($line->removeLink());
        $this->assertSame([4], $this->quantities());
        $this->get($line->removeAllLink());
        $this->assertSame([], $this->quantities());
    }

    public function testSixLanguagesHaveTheSameTexts(): void
    {
        $texts = [];
        foreach (['en', 'nl', 'de', 'fr', 'it', 'es'] as $language) {
            $entities = Yaml::parseFile(__DIR__ . '/../../lang/' . $language . '.yml')[$language];
            foreach ($entities as $entity => $strings) {
                foreach ($strings as $name => $text) {
                    $this->assertNotSame('', $text, "$language $entity.$name");
                    preg_match_all('/{\w+}/', $text, $placeholders);
                    sort($placeholders[0]);
                    $texts[$language][$entity . '.' . $name] = implode(' ', $placeholders[0]);
                }
            }
            ksort($texts[$language]);
            $this->assertSame($texts['en'], $texts[$language], $language);
        }
    }

    /**
     * A line in the visitor's cart, with the optional Component C unless other choices are given.
     *
     * @param list<int>|null $choices
     */
    private function line(?array $choices = null, ?BundleProduct $bundle = null): BundleOrderItem
    {
        $choices ??= [$this->item('item_c')->ID];
        $bundle ??= $this->objFromFixture(BundleProduct::class, 'bundle');
        $line = ShoppingCart::singleton()->add(
            $bundle,
            1,
            $choices === [] ? [] : ['SelectedItemIDs' => implode(',', $choices)]
        );
        $this->assertInstanceOf(BundleOrderItem::class, $line, (string) ShoppingCart::singleton()->getMessage());

        return $line;
    }

    private function place(BundleOrderItem $line): BundleOrderItem
    {
        $order = $line->Order();
        $order->Email = 'customer@example.com';
        $order->write();
        $processor = OrderProcessor::create($order);
        $this->assertTrue($processor->placeOrder(), (string) $processor->getError());

        return $this->reload($line);
    }

    private function reload(BundleOrderItem $line): BundleOrderItem
    {
        DataObject::flush_and_destroy_cache();

        return BundleOrderItem::get()->byID($line->ID);
    }

    private function withoutRecord(BundleOrderItem $line): BundleOrderItem
    {
        DB::prepared_query(
            'UPDATE "SilverShop_BundleOrderItem" SET "PlacedContents" = NULL WHERE "ID" = ?',
            [$line->ID]
        );

        return $line;
    }

    /**
     * @return list<array{string, int, bool}>
     */
    private function contents(BundleOrderItem $line): array
    {
        $contents = [];
        foreach ($line->LineContents() as $part) {
            $contents[] = [$part->Title, $part->Quantity, $part->IsChosen];
        }

        return $contents;
    }

    /**
     * @return list<int>
     */
    private function quantities(): array
    {
        DataObject::flush_and_destroy_cache();

        return array_map('intval', array_values(Order::get()->first()->Items()->column('Quantity')));
    }

    private function item(string $name): BundleItem
    {
        return $this->objFromFixture(BundleItem::class, $name);
    }

    private function rename(string $name, string $title): void
    {
        $product = $this->objFromFixture(Product::class, $name);
        $product->Title = $title;
        $product->write();
        $product->publishRecursive();
    }

    private function variation(Product $product, string $size): Variation
    {
        $type = AttributeType::find_or_make('Size');
        $value = AttributeValue::create(['TypeID' => $type->ID, 'Value' => $size]);
        $value->write();
        $variation = Variation::create(['ProductID' => $product->ID, 'Price' => 5, 'InternalItemID' => $size]);
        $variation->write();
        $variation->AttributeValues()->add($value);
        $variation->publishSingle();

        return $variation;
    }
}
