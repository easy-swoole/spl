<?php

namespace EasySwoole\Spl\Attribute;


use EasySwoole\Spl\AbstractInterface\ConvertBeanInterface;
use EasySwoole\Spl\SplBean;

#[\Attribute(\Attribute::TARGET_PROPERTY)]
class ConvertBean
{
    /** @var array<string, bool> 缓存目标类是否为 SplBean 子类，避免每次构造重复反射。 */
    private static array $targetTypeCache = [];

    public bool $allowNull = false;

    public bool $iscConvert2SplBean;

    public function __construct(
        public string $className,
        public bool $createObjectWhenNull = false
    ){
        if (!isset(self::$targetTypeCache[$this->className])) {
            $ref = new \ReflectionClass($this->className);
            if ($ref->isSubclassOf(SplBean::class)) {
                if ($ref->isAbstract()) {
                    throw new \InvalidArgumentException("{$this->className} cannot be abstract");
                }
                self::$targetTypeCache[$this->className] = true;
            } elseif ($ref->isSubclassOf(ConvertBeanInterface::class)) {
                self::$targetTypeCache[$this->className] = false;
            } else {
                throw new \InvalidArgumentException("{$this->className} not subclass of " . SplBean::class . ' or ' . ConvertBeanInterface::class);
            }
        }
        $this->iscConvert2SplBean = self::$targetTypeCache[$this->className];
    }
}
