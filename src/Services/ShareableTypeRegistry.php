<?php

namespace NewSolari\Core\Services;

class ShareableTypeRegistry
{
    /**
     * @var array<string, array{model: string, morph_alias: string}>
     */
    protected array $types = [];

    public function register(string $pluralKey, string $modelClass, string $morphAlias): void
    {
        $this->types[$pluralKey] = [
            'model' => $modelClass,
            'morph_alias' => $morphAlias,
        ];
    }

    public function getModelClass(string $pluralKey): ?string
    {
        return $this->types[$pluralKey]['model'] ?? null;
    }

    public function getMorphAlias(string $pluralKey): ?string
    {
        return $this->types[$pluralKey]['morph_alias'] ?? null;
    }

    /**
     * @return array<string, array{model: string, morph_alias: string}>
     */
    public function getAllTypes(): array
    {
        return $this->types;
    }

    public function has(string $pluralKey): bool
    {
        return isset($this->types[$pluralKey]);
    }

    /**
     * @return list<string>
     */
    public function getRegisteredKeys(): array
    {
        return array_keys($this->types);
    }
}
