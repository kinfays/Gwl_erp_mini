<?php

namespace Tests\Support\Validation;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;
use Livewire\Component;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

/**
 * Reads every validation call in app/ (without running it) and says what name each field would be shown with from the
 * names the code itself gives, ignoring the central safety net. Used by the guard test, so a new form is covered the
 * moment it exists.
 *
 * Covered: validate(), validateOnly(), validateWithBag(), Validator::make(), validator(), rules() of form requests and
 * Livewire components, and #[Validate] / #[Rule] properties.
 */
class ValidationInventory
{
    /**
     * Not read: what an assistant's tool arguments are checked with. Their messages are never shown to anyone (only the
     * argument names go back to the model).
     */
    private const SKIPPED = ['app/Services/Agent/', 'app/Services/Commercial/Agent/'];

    /** Rules whose parameters name another field, which the default sentence then prints. */
    private const OTHER_FIELD_RULES = [
        'required_if', 'required_unless', 'required_with', 'required_with_all', 'required_without', 'required_without_all',
        'required_if_accepted', 'required_if_declined', 'prohibited_if', 'prohibited_unless', 'accepted_if', 'declined_if',
        'same', 'different', 'in_array', 'after', 'after_or_equal', 'before', 'before_or_equal', 'gt', 'gte', 'lt', 'lte',
    ];

    /** @var array<string, array{file: string, class: ?string, uses: array<int, string>, methods: array<string, Node\Stmt\ClassMethod>, node: Node\Stmt\ClassLike}> */
    private array $classes = [];

    private NodeFinder $finder;

    /** @var array<int, string> */
    public array $unresolved = [];

    public function __construct(private readonly string $root)
    {
        $this->finder = new NodeFinder;
        $this->parse();
    }

    private function parse(): void
    {
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root.'/app', RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $path = str_replace('\\', '/', $file->getPathname());
            $relative = substr($path, strlen(str_replace('\\', '/', $this->root)) + 1);
            $code = file_get_contents($path);

            // Only files that could matter are parsed: holding every syntax tree would exhaust the test memory limit.
            if (preg_match('/validat|rules\s*\(|#\[Rule|^trait /mi', $code) !== 1) {
                continue;
            }

            $ast = $parser->parse($code);
            $namespace = $this->finder->findFirstInstanceOf($ast, Node\Stmt\Namespace_::class)?->name?->toString();

            foreach ($this->finder->findInstanceOf($ast, Node\Stmt\ClassLike::class) as $class) {
                if (! $class->name) {
                    continue;
                }

                $name = $namespace.'\\'.$class->name->toString();
                $methods = [];

                foreach ($class->getMethods() as $method) {
                    $methods[$method->name->toString()] = $method;
                }

                $uses = [];

                foreach ($class->getTraitUses() as $use) {
                    foreach ($use->traits as $trait) {
                        $uses[] = $trait->getLast();
                    }
                }

                $this->classes[$name] = ['file' => $relative, 'class' => $name, 'uses' => $uses, 'methods' => $methods, 'node' => $class];
            }
        }
    }

    /**
     * Every validated field, once per class that validates it.
     *
     * @return array<int, array{where: string, class: string, field: string, shown: string, explicit: bool, via: string}>
     */
    public function fields(): array
    {
        $fields = [];

        foreach ($this->classes as $name => $info) {
            foreach (self::SKIPPED as $skipped) {
                if (str_starts_with($info['file'], $skipped)) {
                    continue 2;
                }
            }

            // A trait is read as part of every class that uses it, where the names are.
            if ($info['node'] instanceof Node\Stmt\Trait_ || $info['node'] instanceof Node\Stmt\Interface_) {
                continue;
            }

            $reflection = new ReflectionClass($name);

            if ($reflection->isAbstract()) {
                continue;
            }

            $methods = $this->methodsOf($name);
            $classAttributes = $this->classAttributes($reflection);

            // A service with its own validate() method: $this->validate(...) there is not the framework's.
            $ownValidate = isset($methods['validate']) && ! $reflection->isSubclassOf(Component::class);

            foreach ($methods as [$method, $declaredIn]) {
                foreach ($this->sites($method, $ownValidate) as [$rules, $attributes, $line]) {
                    $keys = $this->keys($rules, $method, $methods, []);

                    if ($keys === []) {
                        $this->unresolved[] = $declaredIn.':'.$line;

                        continue;
                    }

                    $names = $attributes === null ? $classAttributes : ($this->literal($attributes, $methods) ?: $classAttributes);
                    $this->add($fields, $declaredIn.':'.$line, $name, $keys, $names);
                }
            }

            // rules() of a form request or a component, which no validate() call in the class needs to name.
            if (isset($methods['rules']) && ($reflection->isSubclassOf(FormRequest::class) || $reflection->isSubclassOf(Component::class))) {
                [$method, $declaredIn] = $methods['rules'];
                $this->add($fields, $declaredIn.':'.$method->getStartLine(), $name, $this->returnedKeys($method, $methods, []), $classAttributes);
            }

            $this->attributeProperties($fields, $reflection, $info, $classAttributes);
        }

        return array_values($fields);
    }

    /**
     * Names the code gives that a person would not recognise.
     *
     * @return array<int, string>
     */
    public function problems(): array
    {
        $problems = [];

        foreach ($this->fields() as $field) {
            $shown = $field['shown'];
            $reason = match (true) {
                preg_match('/\.[^ ]|\*/', $shown) === 1 => 'has a prefix',
                str_contains($shown, '_') => 'has an underscore',
                preg_match('/\bids?\b/', $shown) === 1 => 'says "id"',
                ! $field['explicit'] && preg_match('/[a-z][A-Z]/', $field['field']) === 1 => 'is a camelCase property with no name',
                default => null,
            };

            if ($reason !== null) {
                $problems[] = sprintf('%s (%s) %s%s is shown as "%s": %s', $field['where'], class_basename($field['class']), $field['via'], $field['field'], $shown, $reason);
            }
        }

        return array_values(array_unique($problems));
    }

    private function add(array &$fields, string $where, string $class, array $keys, array $names): void
    {
        foreach ($keys as $key => $rules) {
            $key = (string) $key;
            $this->addOne($fields, $where, $class, $key, $names, '');

            foreach ($rules as $rule) {
                [$ruleName, $parameters] = array_pad(explode(':', $rule, 2), 2, null);

                if ($parameters === null || ! in_array($ruleName, self::OTHER_FIELD_RULES, true)) {
                    continue;
                }

                $others = str_starts_with($ruleName, 'required_with')
                    ? explode(',', $parameters)
                    : [explode(',', $parameters)[0]];

                foreach ($others as $other) {
                    // after:today and gt:0 compare with a value, not a field.
                    if (is_numeric($other) || strtotime($other) !== false || $other === '') {
                        continue;
                    }

                    $this->addOne($fields, $where, $class, $other, $names, $key.' -> '.$ruleName.' ');
                }
            }
        }
    }

    private function addOne(array &$fields, string $where, string $class, string $key, array $names, string $via): void
    {
        $concrete = str_replace('*', '0', $key);
        $validator = new Validator(app('translator'), [], [], [], $names);
        $shown = $validator->getDisplayableAttribute($concrete);
        $fallback = str_replace('_', ' ', Str::snake($concrete));

        $fields[$class.'|'.$key.'|'.$via.'|'.$shown] = [
            'where' => $where,
            'class' => $class,
            'field' => $key,
            'shown' => $shown,
            'explicit' => $shown !== $fallback || $this->named($concrete, $names),
            'via' => $via,
        ];
    }

    private function named(string $key, array $names): bool
    {
        foreach (array_keys($names) as $named) {
            if ($named === $key || preg_match('#^'.str_replace('\*', '[^.]*', preg_quote((string) $named, '#')).'$#', $key) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, array{0: Node\Stmt\ClassMethod, 1: string}> */
    private function methodsOf(string $class): array
    {
        $methods = [];
        $info = $this->classes[$class] ?? null;

        if (! $info) {
            return [];
        }

        foreach ($info['methods'] as $name => $method) {
            $methods[$name] = [$method, $info['file']];
        }

        foreach ($info['uses'] as $trait) {
            foreach ($this->classes as $candidate => $other) {
                if ($other['node'] instanceof Node\Stmt\Trait_ && class_basename($candidate) === $trait) {
                    $methods += $this->methodsOf($candidate);
                }
            }
        }

        $parent = get_parent_class($class);

        if ($parent && isset($this->classes[$parent])) {
            $methods += $this->methodsOf($parent);
        }

        return $methods;
    }

    /** @return array<int, array{0: Node\Expr, 1: ?Node\Expr, 2: int}> rules, attributes, line */
    private function sites(Node\Stmt\ClassMethod $method, bool $ownValidate): array
    {
        $sites = [];
        $calls = $this->finder->find((array) $method->stmts, fn (Node $node) => $node instanceof Node\Expr\MethodCall
            || $node instanceof Node\Expr\StaticCall || $node instanceof Node\Expr\FuncCall);

        foreach ($calls as $call) {
            if ($call->isFirstClassCallable()) {
                continue;
            }

            $name = $call instanceof Node\Expr\FuncCall
                ? ($call->name instanceof Node\Name ? $call->name->toString() : '')
                : ($call->name instanceof Node\Identifier ? $call->name->toString() : '');

            [$rulesAt, $attributesAt] = match (true) {
                $name === 'validate' && $call instanceof Node\Expr\MethodCall => [0, 2],
                $name === 'validateOnly' => [1, 3],
                $name === 'validateWithBag' => [1, 3],
                $name === 'make' && $call instanceof Node\Expr\StaticCall && $call->class instanceof Node\Name && $call->class->getLast() === 'Validator' => [1, 3],
                $name === 'validator' && $call instanceof Node\Expr\FuncCall => [1, 3],
                default => [null, null],
            };

            if ($rulesAt === null) {
                continue;
            }

            $rules = $this->argument($call->getArgs(), $rulesAt, 'rules');

            // validator()->validate() on an already built validator, and Auth::guard()->validate(credentials).
            if (! $rules || $this->isCredentialCheck($call) || ($ownValidate && $this->isOnThis($call))) {
                continue;
            }

            $sites[] = [$rules, $this->argument($call->getArgs(), $attributesAt, 'attributes'), $call->getStartLine()];
        }

        return $sites;
    }

    private function isOnThis(Node\Expr $call): bool
    {
        return $call instanceof Node\Expr\MethodCall && $call->var instanceof Node\Expr\Variable && $call->var->name === 'this';
    }

    private function isCredentialCheck(Node\Expr $call): bool
    {
        return $call instanceof Node\Expr\MethodCall
            && $call->var instanceof Node\Expr\StaticCall
            && $call->var->name instanceof Node\Identifier
            && $call->var->name->toString() === 'guard';
    }

    private function argument(array $args, int $position, string $named): ?Node\Expr
    {
        foreach ($args as $index => $arg) {
            if ($arg->name?->toString() === $named || ($arg->name === null && $index === $position)) {
                return $arg->value;
            }
        }

        return null;
    }

    /** @return array<string, array<int, string>> field => the string rules written for it */
    private function keys(Node\Expr $expression, Node\Stmt\ClassMethod $scope, array $methods, array $bindings, int $depth = 0): array
    {
        if ($depth > 6) {
            return [];
        }

        $recurse = fn (Node\Expr $next) => $this->keys($next, $scope, $methods, $bindings, $depth + 1);
        $keys = [];

        if ($expression instanceof Node\Expr\Array_) {
            foreach ($expression->items as $item) {
                if ($item->unpack) {
                    $keys = $this->merge($keys, $recurse($item->value));
                } elseif ($item->key !== null) {
                    $key = $this->text($item->key, $bindings);
                    $keys = $this->merge($keys, [$key => $this->strings($item->value)]);
                }
            }

            return $keys;
        }

        if ($expression instanceof Node\Expr\Variable && is_string($expression->name)) {
            foreach ($this->finder->findInstanceOf((array) $scope->stmts, Node\Expr\Assign::class) as $assign) {
                if ($assign->var instanceof Node\Expr\Variable && $assign->var->name === $expression->name) {
                    $keys = $this->merge($keys, $recurse($assign->expr));
                } elseif ($assign->var instanceof Node\Expr\ArrayDimFetch && $assign->var->var instanceof Node\Expr\Variable
                    && $assign->var->var->name === $expression->name && $assign->var->dim) {
                    $keys = $this->merge($keys, [$this->text($assign->var->dim, $bindings) => $this->strings($assign->expr)]);
                }
            }

            return $keys;
        }

        if ($expression instanceof Node\Expr\MethodCall || $expression instanceof Node\Expr\StaticCall) {
            if (! $expression->name instanceof Node\Identifier) {
                return [];
            }

            $name = $expression->name->toString();
            $target = $methods[$name][0] ?? $this->anyMethod($name);

            if (! $target) {
                return [];
            }

            $bound = [];

            foreach ($expression->getArgs() as $index => $arg) {
                if ($arg->value instanceof Node\Scalar\String_ && isset($target->params[$index])) {
                    $bound[$target->params[$index]->var->name] = $arg->value->value;
                }
            }

            foreach ($target->params as $param) {
                if ($param->default instanceof Node\Scalar\String_) {
                    $bound += [$param->var->name => $param->default->value];
                }
            }

            return $this->returnedKeys($target, $methods, $bound, $depth + 1);
        }

        if ($expression instanceof Node\Expr\FuncCall) {
            foreach ($expression->getArgs() as $arg) {
                $keys = $this->merge($keys, $recurse($arg->value));
            }

            return $keys;
        }

        if ($expression instanceof Node\Expr\Match_) {
            foreach ($expression->arms as $arm) {
                $keys = $this->merge($keys, $recurse($arm->body));
            }

            return $keys;
        }

        if ($expression instanceof Node\Expr\Ternary) {
            return $this->merge($expression->if ? $recurse($expression->if) : [], $recurse($expression->else));
        }

        if ($expression instanceof Node\Expr\BinaryOp) {
            return $this->merge($recurse($expression->left), $recurse($expression->right));
        }

        return [];
    }

    private function returnedKeys(Node\Stmt\ClassMethod $method, array $methods, array $bindings, int $depth = 0): array
    {
        $keys = [];

        // Returns inside a closure (a where() clause, say) are not the method's own.
        $returns = $this->finder->findInstanceOf((array) $method->stmts, Node\Stmt\Return_::class);

        foreach ($returns as $return) {
            if ($return->expr) {
                $keys = $this->merge($keys, $this->keys($return->expr, $method, $methods, $bindings, $depth + 1));
            }
        }

        return $keys;
    }

    private function merge(array $first, array $second): array
    {
        foreach ($second as $key => $rules) {
            $first[$key] = array_values(array_unique([...($first[$key] ?? []), ...$rules]));
        }

        return $first;
    }

    private function anyMethod(string $name): ?Node\Stmt\ClassMethod
    {
        $found = [];

        foreach ($this->classes as $info) {
            if (isset($info['methods'][$name]) && $info['methods'][$name]->stmts !== null) {
                $found[] = $info['methods'][$name];
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    /** A key or value as text; a part only known at run time stands for a row number. */
    private function text(Node\Expr $expression, array $bindings): string
    {
        return match (true) {
            $expression instanceof Node\Scalar\String_ => $expression->value,
            $expression instanceof Node\Expr\BinaryOp\Concat => $this->text($expression->left, $bindings).$this->text($expression->right, $bindings),
            $expression instanceof Node\Scalar\InterpolatedString => implode('', array_map(
                fn ($part) => $part instanceof Node\InterpolatedStringPart ? $part->value : $this->text($part, $bindings),
                $expression->parts,
            )),
            $expression instanceof Node\Expr\Variable && isset($bindings[$expression->name]) => $bindings[$expression->name],
            default => '0',
        };
    }

    /** The rules written as plain strings for a field: 'required_if:type,Internal'. */
    private function strings(Node $value): array
    {
        $strings = [];

        foreach ($this->finder->findInstanceOf([$value], Node\Scalar\String_::class) as $string) {
            array_push($strings, ...explode('|', $string->value));
        }

        return $strings;
    }

    /** The names given to one validate() call: an array written there, or a method of the class that returns one. */
    private function literal(Node\Expr $expression, array $methods): array
    {
        if ($expression instanceof Node\Expr\Array_) {
            $names = [];

            foreach ($expression->items as $item) {
                if ($item->unpack) {
                    $names += $this->literal($item->value, $methods);
                } elseif ($item->key !== null && $item->value instanceof Node\Scalar\String_) {
                    $names[$this->text($item->key, [])] = $item->value->value;
                }
            }

            return $names;
        }

        if (($expression instanceof Node\Expr\MethodCall || $expression instanceof Node\Expr\StaticCall) && $expression->name instanceof Node\Identifier) {
            $method = $methods[$expression->name->toString()][0] ?? null;
            $names = [];

            foreach ($method ? $this->finder->findInstanceOf((array) $method->stmts, Node\Expr\Array_::class) : [] as $array) {
                $names += $this->literal($array, $methods);
            }

            return $names;
        }

        return [];
    }

    private function classAttributes(ReflectionClass $class): array
    {
        $method = match (true) {
            $class->isSubclassOf(FormRequest::class) => 'attributes',
            $class->isSubclassOf(Component::class) => 'validationAttributes',
            default => null,
        };

        if ($method === null || ! $class->hasMethod($method)) {
            return [];
        }

        return $class->getMethod($method)->invoke($class->newInstance());
    }

    private function attributeProperties(array &$fields, ReflectionClass $class, array $info, array $classAttributes): void
    {
        foreach ($class->getProperties() as $property) {
            foreach ($property->getAttributes() as $attribute) {
                if (! in_array(class_basename($attribute->getName()), ['Validate', 'Rule'], true)) {
                    continue;
                }

                $arguments = $attribute->getArguments();
                $names = $classAttributes;
                $label = $arguments['as'] ?? $arguments['attribute'] ?? null;

                if (is_string($label)) {
                    $names[$property->getName()] = $label;
                }

                $this->addOne($fields, $info['file'].':'.$property->getName(), $class->getName(), $property->getName(), $names, '#[Validate] ');
            }
        }
    }
}
