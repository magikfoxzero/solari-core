<?php

namespace NewSolari\Core\Module\Contracts;

interface ModuleInterface
{
    public function getId(): string;
    public function getName(): string;
    public function getVersion(): string;
    public function getType(): string;

    public function install(): void;
    public function uninstall(): void;
    public function enable(): void;
    public function disable(): void;

    /**
     * @return array<string, string> module id => version constraint
     */
    public function getDependencies(): array;
    /**
     * @return array<string, string> module id => version constraint
     */
    public function getOptionalDependencies(): array;
    public function getServiceContract(): ?string;
    /**
     * @return array<mixed>|null the "frontend" section of module.json (decoded JSON)
     */
    public function getFrontendManifest(): ?array;
}
