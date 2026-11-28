<?php

namespace EasySwoole\Spl;

use EasySwoole\Spl\Attribute\ConvertBean;
use EasySwoole\Spl\Attribute\ConvertBeanList;
use EasySwoole\Spl\AbstractInterface\ConvertBeanInterface;

class SplBean implements \JsonSerializable
{
    const FILTER_NOT_NULL = 1;
    const FILTER_NOT_EMPTY = 2;
    const FILTER_NULL = 3;
    const FILTER_EMPTY = 4;

    /** @var array<class-string, array<string, array{
     *     property: \ReflectionProperty,
     *     attributes: list<\ReflectionAttribute>,
     *     isPromoted: bool,
     *     defaultValue: mixed,
     *     hasType: bool,
     *     allowsNull: bool
     * }>> */
    private static array $propertyMetadata = [];

    /** 仅共享反射描述符与静态类型信息，Attribute 实例和转换业务对象仍属于每个 Bean。 */
    private static function metadataFor(string $class): array
    {
        if (!isset(self::$propertyMetadata[$class])) {
            $metadata = [];
            foreach ((new \ReflectionClass($class))->getProperties(
                \ReflectionProperty::IS_PUBLIC | \ReflectionProperty::IS_PROTECTED
            ) as $property) {
                if (!$property->isStatic()) {
                    $type = $property->getType();
                    $metadata[$property->name] = [
                        'property' => $property,
                        'attributes' => $property->getAttributes(ConvertBean::class, \ReflectionAttribute::IS_INSTANCEOF),
                        'isPromoted' => $property->isPromoted(),
                        'defaultValue' => $property->hasDefaultValue() ? $property->getDefaultValue() : null,
                        'hasType' => $type !== null,
                        'allowsNull' => $type !== null && $type->allowsNull(),
                    ];
                }
            }
            self::$propertyMetadata[$class] = $metadata;
        }
        return self::$propertyMetadata[$class];
    }

    private array|null $properties = null;

    private array $convertMap = [];

    public function __construct(?array $data = null)
    {
        $this->initProperties($data);
        if ($data) {
            $this->restore($data);
        }
        $this->initialize();
    }

    final public function allProperty(array|null $data = null): array
    {
        $this->initProperties($data);
        return array_keys($this->properties);
    }

    private function initProperties(?array $data = null): void
    {
        if ($this->properties !== null) {
            return;
        }
        $this->properties = [];
        foreach (self::metadataFor(static::class) as $name => $metadata) {
            $property = $metadata['property'];
            $attributes = $metadata['attributes'];
            $convertBean = isset($attributes[0]) ? $attributes[0]->newInstance() : null;
            // 构造器提升属性已由 PHP 赋值，不再以属性默认值覆盖；转换元数据仍正常登记。
            $preservePromoted = $metadata['isPromoted'] && $property->isInitialized($this);
            /** @var ConvertBean|null $convertBean */
            if ($convertBean) {
                if ($metadata['hasType']) {
                    $convertBean->allowNull = $metadata['allowsNull'];
                }
                if (!$preservePromoted && ($data === null || !array_key_exists($name, $data))) {
                    if ($convertBean->allowNull) {
                        $this->{$name} = null;
                    } elseif ($convertBean->createObjectWhenNull) {
                        $this->{$name} = self::createDefaultConvertedValue($convertBean);
                    } else {
                        throw new \InvalidArgumentException(
                            "data for property {$name} at class " . static::class . ' cannot be null'
                        );
                    }
                }
                $this->properties[$name] = true;
                $this->convertMap[$name] = $convertBean;
            } else {
                if (!$preservePromoted) {
                    if ($metadata['defaultValue'] !== null) {
                        $this->{$name} = $metadata['defaultValue'];
                    } elseif ($metadata['allowsNull']) {
                        $this->{$name} = null;
                    }
                }
                $this->properties[$name] = true;
            }
        }
    }

    public function toArray(int|callable|null $filter = null): array
    {
        $data = [];
        foreach (self::metadataFor(static::class) as $key => $meta) {
            if (!$meta['property']->isInitialized($this)) {
                $data[$key] = null;
                continue;
            }
            $val = $this->{$key};
            $data[$key] = (is_object($val) || is_array($val)) ? self::serializeValue($val) : $val;
        }
        if (is_callable($filter)) {
            return array_filter($data, $filter);
        }
        return match ($filter) {
            self::FILTER_NOT_NULL => array_filter($data, static fn($val): bool => !is_null($val)),
            self::FILTER_NOT_EMPTY => array_filter($data, static fn($val): bool => !empty($val)),
            self::FILTER_NULL => array_filter($data, static fn($val): bool => is_null($val)),
            self::FILTER_EMPTY => array_filter($data, static fn($val): bool => empty($val)),
            default => $data,
        };
    }

    private static function serializeValue(mixed $value): mixed
    {
        if ($value instanceof SplBean) {
            return $value->jsonSerialize();
        }
        if ($value instanceof ConvertBeanInterface) {
            return $value->toValue();
        }
        if (is_array($value)) {
            // 构建新数组，避免原地写回穿透修改含引用元素（&$var）的外部变量。
            $result = [];
            foreach ($value as $k => $item) {
                $result[$k] = (is_object($item) || is_array($item)) ? self::serializeValue($item) : $item;
            }
            return $result;
        }
        return $value;
    }

    final public function getProperty(string $name): mixed
    {
        $metadata = self::metadataFor(static::class);
        if (isset($metadata[$name]) && $metadata[$name]['property']->isInitialized($this)) {
            return $this->{$name};
        }
        return null;
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function __toString(): string
    {
        return json_encode($this->jsonSerialize(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    protected function initialize(): void
    {
    }

    public function restore(array $data = []): static
    {
        $this->initProperties($data);
        foreach ($data as $key => $val) {
            if (!isset($this->properties[$key])) {
                continue;
            }
            if (isset($this->convertMap[$key])) {
                /** @var ConvertBean $convert */
                $convert = $this->convertMap[$key];
                if ($val === null) {
                    if ($convert->allowNull) {
                        $this->{$key} = null;
                    } elseif ($convert->createObjectWhenNull) {
                        $this->{$key} = self::createDefaultConvertedValue($convert);
                    } else {
                        throw new \InvalidArgumentException(
                            "data for property {$key} at class " . static::class . ' cannot be null'
                        );
                    }
                    continue;
                }
                if ($convert instanceof ConvertBeanList) {
                    $this->{$key} = self::convertListValue($convert, $key, $val);
                } else {
                    $this->{$key} = self::convertSingleValue($convert, $key, $val);
                }
            } else {
                $this->{$key} = $val;
            }
        }
        return $this;
    }

    private static function createDefaultConvertedValue(ConvertBean $convert): mixed
    {
        if ($convert instanceof ConvertBeanList) {
            return [];
        }
        $class = $convert->className;
        if ($convert->iscConvert2SplBean) {
            return new $class();
        }
        return $class::toObject(null);
    }

    private static function convertListValue(ConvertBeanList $convert, string $key, mixed $val): array
    {
        if (is_string($val)) {
            $trimmed = ltrim($val);
            if ($trimmed === '' || $trimmed[0] !== '[') {
                throw new \InvalidArgumentException("data for property {$key} at class {$convert->className} not a json array format");
            }
            $decoded = json_decode($trimmed, true);
            if (!is_array($decoded) || !array_is_list($decoded)) {
                throw new \InvalidArgumentException("data for property {$key} at class {$convert->className} not a json array format");
            }
            $val = $decoded;
        }
        if (!is_array($val)) {
            throw new \InvalidArgumentException("data for property {$key} at class {$convert->className} must be an array");
        }
        $result = [];
        foreach ($val as $index => $item) {
            $result[$index] = self::convertSingleValue($convert, "{$key}[{$index}]", $item);
        }
        return $result;
    }

    private static function convertSingleValue(ConvertBean $convert, string $key, mixed $val): object
    {
        $class = $convert->className;
        if ($convert->iscConvert2SplBean) {
            if (is_array($val)) {
                return new $class($val);
            }
            if (is_string($val)) {
                $arr = json_decode($val, true);
                if (is_array($arr)) {
                    return new $class($arr);
                }
                throw new \InvalidArgumentException("data for property {$key} at class {$class} not a json format");
            }
            if ($val instanceof $class) {
                return $val;
            }
            throw new \InvalidArgumentException("invalid data for property {$key} at class {$class}");
        }
        if ($val instanceof $class) {
            return $val;
        }
        return $class::toObject($val);
    }
}
