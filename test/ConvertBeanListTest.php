<?php

declare(strict_types=1);

namespace EasySwoole\Spl\Test;

use EasySwoole\Spl\AbstractInterface\ConvertBeanInterface;
use EasySwoole\Spl\Attribute\ConvertBeanList;
use EasySwoole\Spl\SplBean;
use PHPUnit\Framework\TestCase;

final class ConvertBeanListTest extends TestCase
{
    public function testConvertsSplBeanListFromArrayJsonAndInstances(): void
    {
        $existing = new ListItemBean(['id' => 3, 'name' => 'third']);
        $order = new ListOrderBean([
            'items' => [
                ['id' => 1, 'name' => 'first'],
                '{"id":2,"name":"second"}',
                $existing,
            ],
            'amounts' => [100, new MoneyValue(250)],
        ]);

        self::assertCount(3, $order->items);
        self::assertInstanceOf(ListItemBean::class, $order->items[0]);
        self::assertSame(1, $order->items[0]->id);
        self::assertSame('second', $order->items[1]->name);
        self::assertSame($existing, $order->items[2]);

        self::assertCount(2, $order->amounts);
        self::assertInstanceOf(MoneyValue::class, $order->amounts[0]);
        self::assertSame(100, $order->amounts[0]->cents);
        self::assertSame(250, $order->amounts[1]->cents);

        // 完整往返序列化
        self::assertSame([
            'items' => [
                ['id' => 1, 'name' => 'first'],
                ['id' => 2, 'name' => 'second'],
                ['id' => 3, 'name' => 'third'],
            ],
            'amounts' => [100, 250],
            'optionalItems' => null,
        ], $order->toArray());

        // 支持整个字段传入 JSON 数组字符串
        $fromJson = new ListOrderBean(['items' => '[{"id":9,"name":"from-json"}]']);
        self::assertCount(1, $fromJson->items);
        self::assertSame(9, $fromJson->items[0]->id);
    }

    public function testDefaultsAndNullableBehavior(): void
    {
        $empty = new ListOrderBean();
        self::assertSame([], $empty->items);
        self::assertSame([], $empty->amounts);
        self::assertNull($empty->optionalItems);

        $empty->restore(['optionalItems' => [['id' => 5, 'name' => 'opt']]]);
        self::assertCount(1, $empty->optionalItems);
        self::assertSame(5, $empty->optionalItems[0]->id);

        $empty->restore(['optionalItems' => null]);
        self::assertNull($empty->optionalItems);

        // 非空且 createEmptyListWhenNull=true 时，显式传入 null 也重置为空数组
        $fromNull = new ListOrderBean(['items' => null, 'amounts' => null]);
        self::assertSame([], $fromNull->items);
        self::assertSame([], $fromNull->amounts);

        $fromNull->restore(['items' => [['id' => 1, 'name' => 'a']]]);
        self::assertCount(1, $fromNull->items);
        $fromNull->restore(['items' => null]);
        self::assertSame([], $fromNull->items);
    }

    public function testStrictNonNullListRejectsMissingAndInvalidInput(): void
    {
        try {
            new StrictListOrderBean();
            self::fail('Expected missing non-null list to throw');
        } catch (\Exception $e) {
            self::assertStringContainsString('cannot be null', $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        new ListOrderBean(['items' => 'not-json']);
    }

    public function testJsonObjectStringIsRejectedForConvertBeanList(): void
    {
        foreach (['{}', '{"first":{"id":9,"name":"obj"}}'] as $jsonObject) {
            try {
                new ListOrderBean(['items' => $jsonObject]);
                self::fail('Expected JSON object string to be rejected by ConvertBeanList');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('not a json array format', $e->getMessage());
            }
        }
    }
}

class ListItemBean extends SplBean
{
    public int $id = 0;
    public string $name = '';
}

class MoneyValue implements ConvertBeanInterface
{
    public function __construct(public int $cents) {}

    public static function toObject(mixed $data): object
    {
        return new self((int)$data);
    }

    public function toValue(): int
    {
        return $this->cents;
    }
}

class ListOrderBean extends SplBean
{
    /** @var list<ListItemBean> */
    #[ConvertBeanList(ListItemBean::class)]
    public array $items;

    /** @var list<MoneyValue> */
    #[ConvertBeanList(MoneyValue::class)]
    public array $amounts;

    /** @var list<ListItemBean>|null */
    #[ConvertBeanList(ListItemBean::class)]
    public ?array $optionalItems;
}

class StrictListOrderBean extends SplBean
{
    #[ConvertBeanList(ListItemBean::class, false)]
    public array $items;
}
