<?php

declare(strict_types=1);

namespace Medienreaktor\ContentRepository\Commands\Import;

/**
 * Whether a property value a node holds is the one the file asks for, so that an import writes
 * only what changed.
 *
 * The two sides do not come from the same place: one is what the Content Repository deserialized,
 * the other what the file's string was converted to, or a node type's raw default. So values are
 * compared by what they are rather than by identity: an entity by its persistence identifier, a
 * date by its instant and offset, a list by its items in order.
 *
 * The comparison errs one way only. Two values it cannot tell apart for certain -- an object it
 * knows no identity for -- count as different, and the import writes the value again, which is
 * what it did before it compared anything. Counting two different values as equal would leave the
 * node behind the file, so that never happens on a guess.
 */
final readonly class PropertyValueComparison
{
    /**
     * @param \Closure(object):?string $identifierOf the persistence identifier of an entity, null
     *     for an object that is none
     */
    public function __construct(private \Closure $identifierOf)
    {
    }

    public function equals(mixed $a, mixed $b): bool
    {
        $a = $this->normalize($a);
        $b = $this->normalize($b);

        return $a !== self::incomparable() && $b !== self::incomparable() && $a === $b;
    }

    private function normalize(mixed $value): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        if (is_array($value)) {
            $normalized = [];

            foreach ($value as $key => $item) {
                $item = $this->normalize($item);

                if ($item === self::incomparable()) {
                    return self::incomparable();
                }

                $normalized[$key] = $item;
            }

            return $normalized;
        }

        if ($value instanceof \DateTimeInterface) {
            return 'date:' . $value->format('Y-m-d\TH:i:s.uP');
        }

        if ($value instanceof \BackedEnum) {
            return 'enum:' . $value::class . ':' . $value->value;
        }

        if (!is_object($value)) {
            return self::incomparable();
        }

        $identifier = ($this->identifierOf)($value);

        if ($identifier !== null) {
            return 'entity:' . $identifier;
        }

        if ($value instanceof \JsonSerializable) {
            $serialized = $this->normalize($value->jsonSerialize());

            return $serialized === self::incomparable() ? $serialized : ['json:' . $value::class => $serialized];
        }

        return self::incomparable();
    }

    /** A marker no normalized value can equal. */
    private static function incomparable(): string
    {
        return "\0incomparable";
    }
}
