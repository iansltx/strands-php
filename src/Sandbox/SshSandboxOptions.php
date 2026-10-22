<?php

declare(strict_types=1);

namespace Strands\Sandbox;

use InvalidArgumentException;
use Strands\Sandbox\Internal\RemoteSandboxArguments;

final readonly class SshSandboxOptions
{
    /**
     * Exact AppSec-reviewed option names from upstream 823eabffa8a18de92a781697eafb3c221103169e.
     * Command execution, forwarding, config loading, and unknown options are excluded.
     * @var list<string>
     */
    private const array ALLOWED_SSH_OPTIONS = [
        'addressfamily',
        'bindaddress',
        'bindinterface',
        'canonicaldomains',
        'canonicalizefallbacklocal',
        'canonicalizehostname',
        'canonicalizemaxdots',
        'canonicalizepermittedcnames',
        'checkhostip',
        'ciphers',
        'compression',
        'connectionattempts',
        'connecttimeout',
        'hostkeyalgorithms',
        'hostname',
        'identitiesonly',
        'ipqos',
        'kbdinteractiveauthentication',
        'kexalgorithms',
        'loglevel',
        'macs',
        'numberofpasswordprompts',
        'passwordauthentication',
        'port',
        'preferredauthentications',
        'pubkeyacceptedalgorithms',
        'pubkeyauthentication',
        'rekeylimit',
        'serveralivecountmax',
        'serveraliveinterval',
        'tcpkeepalive',
        'updatehostkeys',
        'user',
        'verifyhostkeydns',
    ];

    /** @var list<string> */
    public array $sshOptions;

    /**
     * @param string $host SSH destination, e.g. user@host, a host alias, or an IP address.
     * @param string $workingDir Remote POSIX working directory.
     * @param list<string> $sshOptions Additional configuration entries, each passed as one -o argument.
     * @param bool $allowUnknownHosts False uses accept-new (TOFU); true disables host key verification.
     * @param bool $allowUnsafeSshOptions Explicitly bypasses the allowlist, potentially enabling local command execution.
     */
    public function __construct(
        public string $host,
        public string $workingDir,
        public ?string $identityFile = null,
        public int $port = 22,
        array $sshOptions = [],
        public bool $allowUnknownHosts = false,
        public bool $allowUnsafeSshOptions = false,
    ) {
        RemoteSandboxArguments::validate($host, 'host', allowEmpty: false);
        if (trim($host) === '' || str_starts_with(ltrim($host), '-') || preg_match('/[\x00-\x1f\x7f]/', $host) === 1) {
            throw new InvalidArgumentException('host must be an SSH destination, not an option or control-character string');
        }
        RemoteSandboxArguments::validate($workingDir, 'workingDir');
        if ($identityFile !== null) {
            RemoteSandboxArguments::validate($identityFile, 'identityFile');
        }
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('port must be between 1 and 65535');
        }
        if (!array_is_list($sshOptions)) {
            throw new InvalidArgumentException('sshOptions must be a list of strings');
        }
        $validated = [];
        foreach ($sshOptions as $option) {
            if (!is_string($option)) {
                throw new InvalidArgumentException('sshOptions must be a list of strings');
            }
            RemoteSandboxArguments::validate($option, 'sshOptions entry');
            if (strpbrk($option, "\r\n") !== false) {
                throw new InvalidArgumentException('sshOptions entries must be single configuration lines');
            }
            if (!$allowUnsafeSshOptions) {
                // Split only on the first '=' or whitespace, matching both upstream oracles.
                $tokens = preg_split('/(*UCP)[=\s]/u', $option, 2);
                $name = $tokens === false ? $option : $tokens[0];
                if (!in_array(strtolower($name), self::ALLOWED_SSH_OPTIONS, true)) {
                    throw new InvalidArgumentException("SSH option \"{$name}\" is not allowed. Set allowUnsafeSshOptions=true to bypass.");
                }
            }
            // Copy string values rather than retaining caller-owned array references:
            // a later mutation must not bypass constructor-time allowlist validation.
            $validated[] = $option;
        }
        $this->sshOptions = $validated;
    }
}
