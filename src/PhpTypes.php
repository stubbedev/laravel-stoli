<?php

declare(strict_types=1);

namespace StubbeDev\LaravelStoli;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Enumerable;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprFloatNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\ParamTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ConstTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NameNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use StubbeDev\LaravelStoli\Compilers\TypeScript;
use StubbeDev\LaravelStoli\Items\DataType;
use Throwable;

/**
 * The TypeScript type of a PHP type: a native type, or the PHPDoc type a @var, @param
 * or @return tag gives it, with the types the typescript-transformer generated for the
 * classes it names.
 *
 * PHPDoc types are converted recursively: `ApiResponseData<list<UserData>|null>`,
 * `array<string, UserData>` and `array{user: UserData, total?: int}` all come out as
 * their TypeScript counterparts. A type with any part that cannot be converted is not
 * guessed at: the whole type is left unresolved.
 *
 * How a transformed class is referenced is up to TransformedTypes.
 */
final class PhpTypes
{
    /**
     * PHPDoc types that are not classes.
     */
    private const SCALARS = [
        'null' => 'null',
        'void' => 'void',
        'bool' => 'boolean',
        'boolean' => 'boolean',
        'true' => 'true',
        'false' => 'false',
        'int' => 'number',
        'integer' => 'number',
        'positive-int' => 'number',
        'negative-int' => 'number',
        'non-negative-int' => 'number',
        'non-positive-int' => 'number',
        'non-zero-int' => 'number',
        'float' => 'number',
        'double' => 'number',
        'numeric' => 'number',
        'string' => 'string',
        'non-empty-string' => 'string',
        'non-falsy-string' => 'string',
        'truthy-string' => 'string',
        'numeric-string' => '`${number}`',
        'lowercase-string' => 'string',
        'class-string' => 'string',
        'array-key' => 'string | number',
        'scalar' => 'string | number | boolean',
        'mixed' => 'unknown',
        'object' => 'Record<string, unknown>',
    ];

    /**
     * Array types that hold items, with whether they are always lists.
     */
    private const ARRAYS = [
        'array' => false,
        'non-empty-array' => false,
        'iterable' => false,
        'list' => true,
        'non-empty-list' => true,
    ];

    /**
     * Keys a collection is sent as a JSON array with.
     */
    private const LIST_KEYS = ['int', 'integer', 'positive-int', 'non-negative-int'];

    public const DATA_COLLECTION = 'Spatie\\LaravelData\\DataCollection';

    /**
     * Collections laravel-data sends wrapped in data/links/meta, by the route service
     * type describing that envelope.
     */
    public const PAGINATED = [
        'Spatie\\LaravelData\\PaginatedDataCollection' => 'Paginated',
        'Spatie\\LaravelData\\CursorPaginatedDataCollection' => 'CursorPaginated',
    ];

    private readonly ClassNameResolver $classNames;

    public function __construct(
        private readonly TransformedTypes $transformed,
        private readonly ?Repository $config = null,
    ) {
        $this->classNames = new ClassNameResolver;
    }

    public function returnType(ReflectionMethod $method): ?DataType
    {
        return $this->returnedBy($method)[0] ?? null;
    }

    public function propertyType(ReflectionProperty $property): ?DataType
    {
        $node = self::tag($property->getDocComment(), 'var')
            ?? ($property->isPromoted() ? self::tag($property->getDeclaringClass()->getConstructor()?->getDocComment() ?? false, 'param', $property->getName()) : null)
            ?? self::node($property->getType());

        return $node === null ? null : $this->type($node, $property->getDeclaringClass());
    }

    /**
     * @return array{DataType, string|null}|null
     */
    public function returnedBy(ReflectionMethod $method): ?array
    {
        $native = $method->getReturnType();
        $node = self::tag($method->getDocComment(), 'return') ?? self::node($native);

        if ($node === null) {
            return null;
        }

        $context = $method->getDeclaringClass();
        $type = $this->type($node, $context);

        if ($type === null) {
            return null;
        }

        $class = $native instanceof ReflectionNamedType && ! $native->isBuiltin()
            ? $native->getName()
            : $this->outerClass($node, $context);

        return [$type, $class];
    }

    /**
     * A native type as the PHPDoc type it is the same as.
     */
    private static function node(?ReflectionType $type): ?TypeNode
    {
        if ($type instanceof ReflectionUnionType) {
            $members = array_map(self::node(...), $type->getTypes());

            return in_array(null, $members, true) ? null : new UnionTypeNode(array_values($members));
        }

        if (! $type instanceof ReflectionNamedType) {
            return null;
        }

        $node = new IdentifierTypeNode($type->isBuiltin() ? $type->getName() : '\\'.$type->getName());

        return $type->allowsNull() && ! in_array($type->getName(), ['null', 'mixed'], true)
            ? new NullableTypeNode($node)
            : $node;
    }

    /**
     * The TypeScript type of a PHPDoc type written in $context.
     *
     * @param  ReflectionClass<object>  $context
     */
    private function type(TypeNode $node, ReflectionClass $context): ?DataType
    {
        return match (true) {
            $node instanceof IdentifierTypeNode => $this->named($node->name, [], $context),
            $node instanceof GenericTypeNode => $this->named(self::writtenName($node->type), array_values($node->genericTypes), $context),
            $node instanceof NullableTypeNode => $this->union([$node->type, new IdentifierTypeNode('null')], $context),
            $node instanceof UnionTypeNode => $this->union(array_values($node->types), $context),
            $node instanceof ArrayTypeNode => $this->type($node->type, $context)?->list(),
            $node instanceof ArrayShapeNode => $this->shape($node, $context),
            $node instanceof ConstTypeNode => self::constant($node),
            default => null,
        };
    }

    /**
     * @param  list<TypeNode>  $nodes
     * @param  ReflectionClass<object>  $context
     */
    private function union(array $nodes, ReflectionClass $context): ?DataType
    {
        $types = $this->types($nodes, $context);

        return $types === null || $types === [] ? null : DataType::union(...$types);
    }

    /**
     * Every one of the types, or null when any of them cannot be converted.
     *
     * @param  list<TypeNode>  $nodes
     * @param  ReflectionClass<object>  $context
     * @return list<DataType>|null
     */
    private function types(array $nodes, ReflectionClass $context): ?array
    {
        $types = [];

        foreach ($nodes as $node) {
            $type = $this->type($node, $context);

            if ($type === null) {
                return null;
            }

            $types[] = $type;
        }

        return $types;
    }

    /**
     * @param  list<TypeNode>  $arguments
     * @param  ReflectionClass<object>  $context
     */
    private function named(string $name, array $arguments, ReflectionClass $context): ?DataType
    {
        $lower = strtolower($name);

        if (isset(self::SCALARS[$lower])) {
            return $arguments === [] ? new DataType(self::SCALARS[$lower]) : null;
        }

        if (isset(self::ARRAYS[$lower])) {
            return $this->collection($arguments, self::ARRAYS[$lower], $context);
        }

        $class = $this->resolveClass($name, $context);

        if ($class === null) {
            return null;
        }

        if (isset(self::PAGINATED[$class])) {
            $item = $arguments === [] ? null : $this->type($arguments[array_key_last($arguments)], $context);
            $envelope = DataType::runtime(self::PAGINATED[$class]);
            $wrap = $this->globalWrap();

            return $item === null ? null : $envelope->withArguments(
                $item,
                ...($wrap === null || $wrap === 'data' ? [] : [new DataType(TypeScript::string($wrap))]),
            );
        }

        if (is_a($class, Enumerable::class, true) || is_a($class, self::DATA_COLLECTION, true)) {
            return $this->collection($arguments, false, $context);
        }

        $arguments = $this->types($arguments, $context);

        return $arguments === null ? null : $this->transformed->find($class, $arguments);
    }

    /**
     * A collection as it is sent: a JSON array, or an object when it is keyed by strings.
     * Without an item type there is nothing to say about it.
     *
     * @param  list<TypeNode>  $arguments  the value type, or the key and value types
     * @param  ReflectionClass<object>  $context
     */
    private function collection(array $arguments, bool $list, ReflectionClass $context): ?DataType
    {
        $value = $arguments === [] ? null : $this->type($arguments[array_key_last($arguments)], $context);

        if ($value === null) {
            return null;
        }

        $key = count($arguments) > 1 ? $arguments[0] : null;

        return $list || $key === null || ($key instanceof IdentifierTypeNode && in_array(strtolower($key->name), self::LIST_KEYS, true))
            ? $value->list()
            : $value->record();
    }

    /**
     * @param  ReflectionClass<object>  $context
     */
    private function shape(ArrayShapeNode $node, ReflectionClass $context): ?DataType
    {
        $properties = [];
        $optional = [];

        foreach ($node->items as $item) {
            $key = match (true) {
                $item->keyName instanceof IdentifierTypeNode => $item->keyName->name,
                $item->keyName instanceof ConstExprStringNode => $item->keyName->value,
                $item->keyName instanceof ConstExprIntegerNode => $item->keyName->value,
                default => null,
            };
            $type = $this->type($item->valueType, $context);

            // An unnamed item makes it a list shape, which is not converted.
            if ($key === null || $type === null) {
                return null;
            }

            $properties[$key] = $type;

            if ($item->optional) {
                $optional[] = $key;
            }
        }

        return DataType::object($properties, $optional);
    }

    private static function constant(ConstTypeNode $node): ?DataType
    {
        $value = $node->constExpr;

        return match (true) {
            $value instanceof ConstExprStringNode => new DataType(TypeScript::string($value->value)),
            $value instanceof ConstExprIntegerNode, $value instanceof ConstExprFloatNode => new DataType(str_replace('_', '', $value->value)),
            default => null,
        };
    }

    /**
     * The class the outermost part of a PHPDoc type names.
     *
     * @param  ReflectionClass<object>  $context
     */
    private function outerClass(TypeNode $node, ReflectionClass $context): ?string
    {
        $name = match (true) {
            $node instanceof IdentifierTypeNode => $node->name,
            $node instanceof GenericTypeNode => self::writtenName($node->type),
            default => null,
        };

        return $name === null ? null : $this->resolveClass($name, $context);
    }

    private static function writtenName(IdentifierTypeNode|NameNode $node): string
    {
        return $node instanceof NameNode ? $node->toCodeString() : $node->name;
    }

    /**
     * @param  ReflectionClass<object>  $context
     * @return class-string|null
     */
    private function resolveClass(string $name, ReflectionClass $context): ?string
    {
        return in_array(strtolower($name), ['self', 'static', '$this'], true)
            ? $context->getName()
            : $this->classNames->resolve($name, $context);
    }

    /**
     * The `data.wrap` key of the laravel-data config: null when responses are not wrapped.
     */
    public function globalWrap(): ?string
    {
        $key = $this->config?->get('data.wrap');

        return is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * @param  'return'|'var'|'param'  $tag
     */
    private static function tag(string|false $docComment, string $tag, ?string $parameter = null): ?TypeNode
    {
        if ($docComment === false) {
            return null;
        }

        try {
            $config = new ParserConfig([]);
            $constExprParser = new ConstExprParser($config);
            $parser = new PhpDocParser($config, new TypeParser($config, $constExprParser), $constExprParser);
            $phpDoc = $parser->parse(new TokenIterator((new Lexer($config))->tokenize($docComment)));
        } catch (Throwable) {
            return null;
        }

        $values = match ($tag) {
            'return' => $phpDoc->getReturnTagValues(),
            'var' => $phpDoc->getVarTagValues(),
            'param' => array_values(array_filter(
                $phpDoc->getParamTagValues(),
                static fn (ParamTagValueNode $value): bool => $value->parameterName === "\${$parameter}",
            )),
        };

        return ($values[0] ?? null)?->type;
    }
}
