<?php

declare(strict_types = 1);

namespace Tak\Attributes;

use Tak\Attributes\Property\Set;

use Tak\Attributes\Property\Get;

use Closure;

use Reflector;

use ReflectionMethod;

use ReflectionProperty;

use ReflectionParameter;

use ReflectionAttribute;

use Error;

use LogicException;

use BadMethodCallException;

use ArgumentCountError;

trait AttributesEngine {
	private static array $metadataCache = array();

	public function __call(string $name,array $args) : mixed {
		return self::invokeValidatedMethod($this,static::class,$name,$args);
	}
	public static function __callStatic(string $name,array $args) : mixed {
		return self::invokeValidatedMethod(null,static::class,$name,$args);
	}
	public function __set(string $name,mixed $value) : void {
		if(property_exists($this,$name)){
			$reflection = new ReflectionProperty($this,$name);
			$identifier = 'property::'.$reflection->getDeclaringClass()->getName().'::'.$reflection->getName();
			if(array_key_exists($identifier,self::$metadataCache) === false){
				self::$metadataCache[$identifier] = self::buildMetadata($reflection);
			}
			$metas = self::$metadataCache[$identifier];
			if(empty($metas['setValidators'])){
				throw new Error('Cannot access property '.static::class.'::$'.$name);
			}
			$null = boolval($metas['allowsNull'] and is_null($value));
			$default = boolval($metas['hasDefault'] and call_user_func($metas['hasDefault']) === $value);
			if($null === false and $default === false){
				foreach($metas['setValidators'] as $validator){
					$value = $validator->check($name,$value);
				}
			}
			$reflection->setValue($this,$value);
		} else {
			throw new Error('Property '.$name.' does not exist on '.static::class);
		}
	}
	public function __get(string $name) : mixed {
		if(property_exists($this,$name)){
			$reflection = new ReflectionProperty($this,$name);
			$identifier = 'property::'.$reflection->getDeclaringClass()->getName().'::'.$reflection->getName();
			if(array_key_exists($identifier,self::$metadataCache) === false){
				self::$metadataCache[$identifier] = self::buildMetadata($reflection);
			}
			$metas = self::$metadataCache[$identifier];
			if(empty($metas['getValidators'])){
				throw new Error('Cannot access property '.static::class.'::$'.$name);
			}
			$value = $reflection->getValue($this);
			foreach($metas['getValidators'] as $validator){
				$value = $validator->check($name,$value);
			}
			return $value;
		} else {
			throw new Error('Property '.$name.' does not exist on '.static::class);
		}
	}
	public function __unset(string $name) : void {
		if(property_exists($this,$name)){
			$reflection = new ReflectionProperty($this,$name);
			$identifier = 'property::'.$reflection->getDeclaringClass()->getName().'::'.$reflection->getName();
			if(array_key_exists($identifier,self::$metadataCache) === false){
				self::$metadataCache[$identifier] = self::buildMetadata($reflection);
			}
			$metas = self::$metadataCache[$identifier];
			if(empty($metas['setValidators'])){
				throw new Error('Cannot unset property '.static::class.'::$'.$name);
			}
			if($reflection->isReadOnly()){
				throw new Error('Cannot unset readonly property '.static::class.'::$'.$name);
			}
			$unset = Closure::bind(static function(object $object,string $property) : void {
					unset($object->$property);
				},null,$reflection->getDeclaringClass()->getName());
			$unset($this,$name);
		} else {
			throw new Error('Property '.$name.' does not exist on '.static::class);
		}
	}
	public function __isset(string $name) : bool {
		if(property_exists($this,$name)){
			$reflection = new ReflectionProperty($this,$name);
			$identifier = 'property::'.$reflection->getDeclaringClass()->getName().'::'.$reflection->getName();
			if(array_key_exists($identifier,self::$metadataCache) === false){
				self::$metadataCache[$identifier] = self::buildMetadata($reflection);
			}
			$metas = self::$metadataCache[$identifier];
			if(empty($metas['setValidators'])){
				return false;
			}
			if($reflection->isInitialized($this) === false){
				return false;
			}
			return $reflection->getValue($this) !== null;
		} else {
			return false;
		}
	}
	private static function invokeValidatedMethod(? object $instance,string $className,string $methodName,array $arguments,bool $isAccessible = false) : mixed {
		if(method_exists($className,$methodName) === false){
			throw new BadMethodCallException('Method '.$className.'::'.$methodName.' does not exist');
		}
		$reflection = new ReflectionMethod($className,$methodName);
		if($reflection->isProtected() === false){
			throw new Error('Call to method '.$className.'::'.$methodName.'() that is not protected');
		}
		if($reflection->isStatic() === false and $instance === null){
			throw new Error('Non-static method '.$className.'::'.$methodName.'() cannot be called statically');
		}
		$identifier = 'method::'.$reflection->getDeclaringClass()->getName().'::'.$reflection->getName();
		if(array_key_exists($identifier,self::$metadataCache) === false){
			self::$metadataCache[$identifier] = self::buildMetadata($reflection);
		}
		$metas = self::$metadataCache[$identifier];
		$parametersName = array_column($metas['parameters'],'name');
		$variadicIndex = array_search(true,array_column($metas['parameters'],'isVariadic'),true);
		$invokeArgs = array();
		$assigned = array();
		foreach($arguments as $key => $value){
			$index = is_string($key) ? array_search($key,$parametersName,true) : $key;
			if($index === false){
				if($variadicIndex === false){
					throw new Error('Unknown named parameter $'.$key);
				} else {
					$index = $variadicIndex;
				}
			}
			if(isset($metas['parameters'][$index]) === false){
				if($variadicIndex === false){
					throw new ArgumentCountError('Too many positional arguments for '.$className.'::'.$methodName.'()');
				} else {
					$index = $variadicIndex;
				}
			}
			$pMeta = $metas['parameters'][$index];
			if($pMeta['isVariadic'] === false){
				if(isset($assigned[$index])){
					throw new Error('Named parameter $'.$pMeta['name'].' overwrites previous argument');
				}
				$assigned[$index] = $pMeta['name'];
			}
			$null = boolval($pMeta['allowsNull'] and is_null($value));
			$default = boolval($pMeta['hasDefault'] and call_user_func($pMeta['hasDefault']) === $value);
			if($null === false and $default === false){
				foreach($pMeta['validators'] as $validator){
					$value = $validator->validate($pMeta['name'],$value);
				}
			}
			$invokeArgs[$key] = $value;
		}
		foreach($metas['parameters'] as $pMeta){
			$isAccessible |= empty($pMeta['validators']) === false;
		}
		$isAccessible |= empty($metas['performers']) === false;
		$isAccessible |= empty($metas['return']) === false;
		if(boolval($isAccessible) === false){
			throw new Error('Call to method '.$className.'::'.$methodName.'() from global scope');
		}
		$run = fn(mixed ...$params) : mixed => $reflection->invokeArgs($reflection->isStatic() ? null : $instance,$params);
		foreach($metas['performers'] as $performer){
			$run = fn(mixed ...$params) : mixed => $performer->invoke($run,$params);
		}
		$result = call_user_func_array($run,$invokeArgs);
		foreach($metas['return'] as $returnFilter){
			$result = $returnFilter->filter($identifier,$result);
		}
		return $result;
	}
	private static function buildMetadata(Reflector $reflection) : array {
		if($reflection instanceof ReflectionMethod){
			$parameters = $reflection->getParameters();
			$args = array();
			foreach($parameters as $parameter){
				if($parameter->isPassedByReference()){
					throw new LogicException('AttributesEngine does not support by-reference parameters');
				}
				$args []= array(
					'name'=>$parameter->getName(),
					'allowsNull'=>$parameter->allowsNull(),
					'isVariadic'=>$parameter->isVariadic(),
					'hasDefault'=>$parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue(...) : false,
					'validators'=>self::resolveAttributeInstances($parameter,ValidatorInterface::class)
				);
			}
			$returnFilters = self::resolveAttributeInstances($reflection,ReturnFilterInterface::class);
			$invokes = self::resolveAttributeInstances($reflection,InvokeInterface::class);
			return array(
				'parameters'=>$args,
				'return'=>$returnFilters,
				'performers'=>$invokes
			);
		} elseif($reflection instanceof ReflectionProperty){
			$type = $reflection->getType();
			return array(
				'name'=>$reflection->getName(),
				'allowsNull'=>boolval($type?->allowsNull() ?? true),
				'hasDefault'=>$reflection->hasDefaultValue() ? $reflection->getDefaultValue(...) : false,
				'setValidators'=>self::resolveAttributeInstances($reflection,Set::class),
				'getValidators'=>self::resolveAttributeInstances($reflection,Get::class)
			);
		} else {
			throw new LogicException('Unsupported reflection type : '.get_debug_type($reflection));
		}
	}
	private static function resolveAttributeInstances(ReflectionMethod | ReflectionProperty | ReflectionParameter $reflection,string $class) : array {
		$attributes = $reflection->getAttributes($class,ReflectionAttribute::IS_INSTANCEOF);
		return array_map(static fn(ReflectionAttribute $attr) : object => $attr->newInstance(),$attributes);
	}
}

?>