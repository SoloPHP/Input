<?php

declare(strict_types=1);

namespace Solo\Input\Tests\Integration\Defaults;

use DateTime;
use PHPUnit\Framework\TestCase;
use Solo\Input\Attributes\{Generator, Input, Items, PostProcess};
use Solo\Input\Attributes\Source\FromContext;
use Solo\Input\Contracts\GeneratorInterface;
use Solo\Input\Contracts\PostProcessorInterface;
use Solo\Input\Exceptions\ValidationException;
use Solo\Input\{InputFactory, Inputs, ProcessContext};
use Solo\Validator\Validator;

final class ConstructorDefaultsTest extends TestCase
{
    private InputFactory $factory;

    protected function setUp(): void
    {
        Inputs::clearCache(Shipment::class);
        Address::$constructed = 0;
        $this->factory = new InputFactory(new Validator());
    }

    public function testInvalidTreeNeverConstructsObjectDefaults(): void
    {
        try {
            $this->factory->fromArray(Shipment::class, ['id' => 'bad', 'address' => null]);
            self::fail('Expected invalid id');
        } catch (ValidationException $e) {
            self::assertSame(0, Address::$constructed);
            self::assertSame(['id' => [['rule' => 'integer']]], $e->getErrors());
        }
    }

    public function testExplicitResetsCreateIndependentDefaultsAndRunPostProcessingOnce(): void
    {
        $first = $this->factory->fromArray(Shipment::class, ['id' => 1, 'date' => null]);
        self::assertSame('2025-01-02', $first->date->format('Y-m-d'));
        $second = (new InputFactory(new Validator()))->fromArray(Shipment::class, ['id' => 2, 'date' => '']);
        self::assertNotSame($first->date, $second->date);
        self::assertSame('2025-01-02', $second->date->format('Y-m-d'));

        $absent = $this->factory->fromArray(Shipment::class, ['id' => 3]);
        self::assertSame('2025-01-01', $absent->date->format('Y-m-d'));
        self::assertSame(['id'], Inputs::provided($absent));
    }

    public function testContextAndGeneratorResetsAreIndependent(): void
    {
        $a = $this->factory->fromArray(SuppliedDefaults::class, [], context: ['date' => null]);
        $b = $this->factory->fromArray(SuppliedDefaults::class, [], context: ['date' => null]);
        self::assertNotSame($a->date, $b->date);
        self::assertNotSame($a->generated, $b->generated);
        self::assertSame(['date', 'generated'], Inputs::provided($b));
    }

    public function testNestedAndListDefaultsAreAlreadyTyped(): void
    {
        foreach ([null, ''] as $reset) {
            $dto = $this->factory->fromArray(Shipment::class, ['id' => 1, 'address' => $reset, 'stops' => $reset]);
            self::assertSame(
                ['id' => 1, 'address' => ['city' => 'Kyiv'], 'stops' => [['city' => 'Lviv']]],
                Inputs::toArray($dto),
            );
        }
        self::assertSame(4, Address::$constructed);
    }

    public function testAnInheritedFieldIsReportedUnderTheInputClassBeingBuilt(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage(
            "Value of 'stops' holds string at key 0, but " . ExpressRoute::class . '::$stops lists ' . Address::class,
        );

        $this->factory->fromArray(ExpressRoute::class, ['stops' => null]);
    }

    public function testSchemaNeverExposesObjectInstances(): void
    {
        $schema = $this->factory->schema(Shipment::class);
        self::assertTrue($schema['date']['hasDefault']);
        self::assertNull($schema['date']['default']);
        self::assertNull($schema['address']['default']);
        self::assertSame([null], $schema['stops']['default']);
        self::assertSame($schema, json_decode(json_encode($schema, JSON_THROW_ON_ERROR), true));
    }
}

#[Input(partial: true)]
final readonly class Shipment
{
    /** @param list<Address> $stops */
    public function __construct(
        public int $id,
        #[PostProcess(NextDay::class)]
        public DateTime $date = new DateTime('2025-01-01'),
        public Address $address = new Address(),
        #[Items(Address::class)]
        public array $stops = [new Address('Lviv')],
    ) {
    }
}

#[Input]
final class Address
{
    public static int $constructed = 0;

    public function __construct(public string $city = 'Kyiv')
    {
        ++self::$constructed;
    }
}

/** @implements PostProcessorInterface<DateTime> */
final class NextDay implements PostProcessorInterface
{
    public function postProcess(mixed $value, ProcessContext $context): DateTime
    {
        $value->modify('+1 day');
        return $value;
    }
}

#[Input]
class Route
{
    /** @param array<mixed> $stops */
    public function __construct(
        #[Items(Address::class)]
        public array $stops = ['Lviv'],
    ) {
    }
}

final class ExpressRoute extends Route
{
}

#[Input]
final readonly class SuppliedDefaults
{
    public function __construct(
        #[FromContext('date')]
        public DateTime $date = new DateTime('2025-01-01'),
        #[Generator(NullGenerator::class)]
        public DateTime $generated = new DateTime('2025-01-01'),
    ) {
    }
}

final class NullGenerator implements GeneratorInterface
{
    public function generate(array $options = []): null
    {
        return null;
    }
}
