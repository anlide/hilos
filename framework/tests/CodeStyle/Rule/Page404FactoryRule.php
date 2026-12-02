<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Rule;

use Hilos\Constants\SignalConstants;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Tests\CodeStyle\CodeStyleRule;
use Hilos\Tests\CodeStyle\Violation;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\ClosureUse;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\StaticVar;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Global_;
use PhpParser\Node\Stmt\Unset_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\ParserFactory;

/** Checks the factory, decoder and outgoing signal forms for a page refusal. */
final class Page404FactoryRule implements CodeStyleRule
{
    public const string ID = 'PAGE-404-FACTORY';

    /** @return string Rule id */
    public function id(): string
    {
        return self::ID;
    }

    /** @return string Owning document */
    public function doc(): string
    {
        return 'docs/agents/architecture/page-head.md';
    }

    /**
     * @param string $relativePath File path relative to the scanned root
     * @param array<int, string|array{0: int, 1: string, 2: int}> $tokens Raw token_get_all() output
     * @return iterable<Violation> Page refusals assembled outside the factory
     */
    public function check(string $relativePath, array $tokens): iterable
    {
        $source = '';
        foreach ($tokens as $token) {
            $source .= is_array($token) ? $token[1] : $token;
        }
        // Both names survive aliasing somewhere in the file, including the DTO's own declaration.
        if (stripos($source, 'PageSubscriptionErrorSignalData') === false && stripos($source, 'SignalConstants') === false) {
            return;
        }

        $nodes = (new ParserFactory())->createForHostVersion()->parse($source);
        $nodes = (new NodeTraverser(new NameResolver(), new ParentConnectingVisitor(true)))->traverse($nodes ?? []);
        $sites = (new NodeFinder())->find($nodes, static fn(Node $node): bool => $node instanceof New_ || $node instanceof ClassConstFetch);
        foreach ($sites as $site) {
            if ($site instanceof New_ && $this->constructsPageDto($site) && !$this->insideDtoFactoryOrDecoder($site)) {
                yield new Violation(
                    self::ID,
                    $relativePath,
                    $site->getStartLine(),
                    'Build the page refusal with PageSubscriptionErrorSignalData::forStatus()',
                );
            }
            if ($site instanceof ClassConstFetch && $this->isClass($site->class, SignalConstants::class)
                && (!$site->name instanceof Identifier || ($site->name->toString() === 'SUBSCRIPTION_PAGE_ERROR' && !$this->hasFactoryPayload($site)))
            ) {
                yield new Violation(
                    self::ID,
                    $relativePath,
                    $site->getStartLine(),
                    'Send the page refusal with PageSubscriptionErrorSignalData::forStatus() directly or via a local assigned once',
                );
            }
        }
    }

    /** @return bool Whether the class name constructs the page refusal DTO */
    private function constructsPageDto(New_ $site): bool
    {
        if ($this->isClass($site->class, PageSubscriptionErrorSignalData::class)) {
            return true;
        }
        if (!$site->class instanceof Name || !in_array($site->class->toLowerString(), ['self', 'static'], true)) {
            return false;
        }
        $owner = $this->ancestor($site, ClassLike::class);
        return $owner instanceof Class_ && $this->isClass($owner->extends, PageSubscriptionErrorSignalData::class);
    }

    /** @return bool Whether the DTO owns the enclosing factory or decoder */
    private function insideDtoFactoryOrDecoder(New_ $site): bool
    {
        $method = $this->ancestor($site, FunctionLike::class);
        $owner = $this->ancestor($site, ClassLike::class);
        return $method instanceof ClassMethod && $owner instanceof Class_
            && $this->isClass($owner->namespacedName, PageSubscriptionErrorSignalData::class)
            && in_array($method->name->toLowerString(), ['forstatus', 'fromarray'], true);
    }

    /** @return bool Whether this occurrence names a recognized send with a factory payload */
    private function hasFactoryPayload(ClassConstFetch $constant): bool
    {
        $call = $this->argumentOwner($constant);
        if ($call instanceof New_ && $this->isClass($call->class, SignalName::class)) {
            $call = $this->argumentOwner($call);
        }
        if ($call === null) {
            return false;
        }
        [$name, $payload] = $this->sendArguments($call);
        if ($name !== $constant || $payload === null) {
            return false;
        }
        return $payload instanceof Variable && is_string($payload->name)
            ? $this->isFactoryLocal($payload, $payload->name)
            : $this->isFactoryExpression($payload);
    }

    /** @return array{?Expr, ?Expr} Signal name and payload in their declared argument slots */
    private function sendArguments(CallLike $call): array
    {
        if ($this->isMethod($call, 'queueaddressedtablesignal')) {
            return [$call->getArg('signalName', 0)?->value, $call->getArg('data', 1)?->value];
        }
        if ($call instanceof New_ && $this->isClass($call->class, SignalDTO::class)) {
            $payload = $call->getArg('data', 3);
        } elseif ($this->isMethod($call, 'queuesignal')) {
            $payload = $call->getArg('signalData', 3);
        } else {
            return [null, null];
        }
        $name = $call->getArg('signalName', 2)?->value;
        return [
            $name instanceof New_ && $this->isClass($name->class, SignalName::class) ? $name->getArg('name', 0)?->value : null,
            $payload?->value,
        ];
    }

    /** @return bool Whether the expression is the factory result, optionally wrapped once */
    private function isFactoryExpression(Expr $value): bool
    {
        if ($value instanceof New_ && $this->isClass($value->class, WebSocketSignalData::class)) {
            $value = $value->getArg('data', 0)?->value;
        }
        return $value instanceof StaticCall && !$value->isPartialFunctionApplication()
            && $this->isClass($value->class, PageSubscriptionErrorSignalData::class)
            && $value->name instanceof Identifier && $value->name->toLowerString() === 'forstatus';
    }

    /**
     * A captured value comes from the scope where the closure was created. Count the binding
     * once in that scope and refuse an unfamiliar use that could write through the variable.
     *
     * @param Node $use Payload argument or closure capturing it
     * @param string $name Local variable name
     * @return bool Whether one preceding assignment supplies the payload
     */
    private function isFactoryLocal(Node $use, string $name): bool
    {
        $scope = $this->ancestor($use, FunctionLike::class);
        if (!$scope instanceof FunctionLike) {
            return false;
        }
        $assignment = null;
        $captured = $scope instanceof ArrowFunction;
        $references = (new NodeFinder())->find($scope, static fn(Node $node): bool => $node instanceof Variable && $node->name === $name);
        foreach ($references as $reference) {
            $parent = $this->parent($reference);
            $owner = $this->ancestor($reference, FunctionLike::class);
            if ($parent instanceof ClosureUse) {
                if ($parent->byRef && ($owner === $scope || $this->ancestor($owner, FunctionLike::class) === $scope)) {
                    return false;
                }
                $captured = $captured || $owner === $scope;
                continue;
            }
            if ($owner !== $scope) {
                continue;
            }
            if ($parent instanceof Assign && $parent->var === $reference) {
                if ($assignment !== null || !$this->isFactoryExpression($parent->expr)) {
                    return false;
                }
                $assignment = $parent;
            } elseif (!$this->isLocalRead($reference)) {
                return false;
            }
        }
        if ($assignment === null) {
            return $captured && $this->isFactoryLocal($scope, $name);
        }
        return !($captured && $scope instanceof Closure) && $this->assignmentPrecedes($assignment, $use);
    }

    /** @return bool Whether the occurrence reads the local by value */
    private function isLocalRead(Variable $reference): bool
    {
        $operand = $reference;
        $parent = $this->parent($operand);
        // A nested offset or destructuring element can still be the target of an assignment.
        while (($parent instanceof ArrayDimFetch && $parent->var === $operand) || ($parent instanceof ArrayItem && $parent->value === $operand)) {
            if ($parent instanceof ArrayItem && $parent->byRef) {
                return false;
            }
            $operand = $parent instanceof ArrayItem ? $this->parent($parent) : $parent;
            $parent = $this->parent($operand);
        }
        if ($parent instanceof Arg && $operand === $reference) {
            $call = $this->argumentOwner($reference);
            return $call !== null && $this->sendArguments($call)[1] === $reference;
        }
        return match (true) {
            $parent instanceof Assign, $parent instanceof AssignOp => $parent->var !== $operand,
            $parent instanceof Foreach_ => $parent->expr === $operand,
            $parent instanceof Param, $parent instanceof Catch_, $parent instanceof StaticVar, $parent instanceof Global_,
            $parent instanceof Unset_, $parent instanceof AssignRef, $parent instanceof PreInc, $parent instanceof PreDec,
            $parent instanceof PostInc, $parent instanceof PostDec => false,
            default => true,
        };
    }

    /** @return bool Whether the assignment is an earlier statement in a block enclosing the use */
    private function assignmentPrecedes(Assign $assignment, Node $use): bool
    {
        $statement = $this->parent($assignment);
        if (!$statement instanceof Expression || $assignment->getEndFilePos() >= $use->getStartFilePos()) {
            return false;
        }
        $block = $this->parent($statement);
        $siblings = $block->stmts ?? [];
        while ($use !== $block && $use !== null) {
            if (in_array($use, $siblings, true)) {
                return true;
            }
            $use = $this->parent($use);
        }
        return false;
    }

    /** @return ?CallLike Call taking the expression as an argument */
    private function argumentOwner(Expr $value): ?CallLike
    {
        $arg = $this->parent($value);
        $call = $arg instanceof Arg ? $this->parent($arg) : null;
        return $call instanceof CallLike && !$call->isPartialFunctionApplication() ? $call : null;
    }

    /** @return bool Whether the call names the given method */
    private function isMethod(CallLike $call, string $name): bool
    {
        return $call instanceof MethodCall && $call->name instanceof Identifier && $call->name->toLowerString() === $name;
    }

    /** @return bool Whether the resolved class operand names the expected class */
    private function isClass(?Node $name, string $class): bool
    {
        if ($name instanceof Name && $name->isSpecialClassName()) {
            $owner = $this->ancestor($name, ClassLike::class);
            if (!$owner instanceof Class_) {
                return false;
            }
            $name = $name->toLowerString() === 'parent' ? $owner->extends : $owner->namespacedName;
        }
        return $name instanceof Name && strcasecmp($name->toString(), $class) === 0;
    }

    /** @return ?Node Nearest enclosing node of this type */
    private function ancestor(Node $node, string $type): ?Node
    {
        while (($node = $this->parent($node)) !== null) {
            if ($node instanceof $type) {
                return $node;
            }
        }
        return null;
    }

    /** @return ?Node Direct parent in the parsed file */
    private function parent(Node $node): ?Node
    {
        return $node->getAttribute('weak_parent')?->get();
    }
}
