<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Service;

/**
 * The eight Collectives OCS calls we are allowed to depend on. Paths are pinned by
 * openapi-collectives-4.4.2.json; see docs/specs/02-integration/api-contract.md §5.
 * Depending on any other route requires updating that contract first.
 */
interface ICollectiveClient {
    /** @return array{id:int,slug:string,circleId:string,name:string} */
    public function create(string $name): array;

    /**
     * `GET /collectives`, matching on `circleId`. Used to adopt a Collective a
     * previous, failed `collective.ensure` attempt already created: a second
     * `create()` for the same Team answers `400 "Collective already exists."`
     * and creates nothing, so without this a retried `ensure` would go dead.
     *
     * @return array{id:int,slug:string,circleId:string,name:string}|null
     */
    public function findByCircleId(string $circleId): ?array;

    /**
     * @return array{id:int,slug:string,circleId:string,name:string}|null
     */
    public function findByName(string $name): ?array;

    public function setEditLevel(int $collectiveId, int $level): void;

    public function setShareLevel(int $collectiveId, int $level): void;

    public function createPage(int $collectiveId, int $parentId, string $title): int;

    /**
     * Content is written over WebDAV, NOT OCS — the OCS API has no content-write
     * route (PUT on the page endpoint is page#moveOrCopy). $collectiveName must be
     * the SANITISED name from the create response.
     */
    public function writePage(string $collectiveName, string $pageTitle, string $markdown): void;

    /** @return list<array{id:int,title:string,parentId:int}> */
    public function listPages(int $collectiveId): array;

    public function trash(int $collectiveId): void;
}
