<?php

declare(strict_types=1);

namespace Strands\Sandbox;

use Strands\Sandbox\Internal\RemoteSandboxArguments;

final readonly class DockerSandboxOptions
{
    /**
     * @param string $container ID or name of an existing running container; ownership stays with the caller.
     * @param string|null $workingDir Null uses the container's configured working directory.
     * @param string|null $user Null uses the container's configured user; otherwise uid, uid:gid, or name.
     */
    public function __construct(
        public string $container,
        public ?string $workingDir = null,
        public ?string $user = null,
    ) {
        RemoteSandboxArguments::validate($container, 'container', allowEmpty: false);
        if ($workingDir !== null) {
            RemoteSandboxArguments::validate($workingDir, 'workingDir');
        }
        if ($user !== null) {
            RemoteSandboxArguments::validate($user, 'user');
        }
    }
}
