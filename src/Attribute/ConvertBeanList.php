<?php

namespace EasySwoole\Spl\Attribute;

#[\Attribute(\Attribute::TARGET_PROPERTY)]
class ConvertBeanList extends ConvertBean
{
    public function __construct(
        string $className,
        bool $createEmptyListWhenNull = true
    ) {
        parent::__construct($className, $createEmptyListWhenNull);
    }
}
