<?php

declare(strict_types=1);

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\DataHubBundle\Proposal\Mcp;

use function array_is_list;
use function array_unique;
use function array_values;
use function bin2hex;
use function get_debug_type;
use function implode;
use function in_array;
use function is_array;
use function json_decode;
use function json_encode;
use const JSON_ERROR_NONE;
use const JSON_INVALID_UTF8_SUBSTITUTE;
use function json_last_error;
use function json_last_error_msg;
use function mb_strlen;
use function mb_substr;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Proposal\ConfigDocument;
use Pimcore\Bundle\DataHubBundle\Proposal\ConfigProposalPolicyInterface;
use Pimcore\Bundle\DataHubBundle\Proposal\ConfigStateNormalizerInterface;
use Pimcore\Bundle\DataHubBundle\Proposal\StoredConfigurationsInterface;
use Pimcore\Bundle\DataHubBundle\Service\AdapterAvailabilityServiceInterface;
use Pimcore\Bundle\DataHubBundle\Utils\Constants\PermissionConstants;
use Pimcore\Bundle\PimcoreAgentBundle\Proposal\ProposalWidgetEmitter;
use Pimcore\Bundle\PimcoreAgentBundle\Security\BoundSessionReferenceResolver;
use Pimcore\Bundle\PimcoreAgentBundle\Service\AgentSessionServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Exception\InvalidMcpToolArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Tool\McpToolErrorHandlerInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\User;
use function random_bytes;
use function rtrim;
use function sprintf;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Throwable;
use function trim;

/**
 * What an adapter's list, get and propose tools do, so each adapter only declares its tools'
 * names and descriptions — an agent picks a tool by those, so they stay the adapter's own.
 *
 * MCP tools bypass the #[IsGranted] / kernel.exception pipeline the Studio controllers rely
 * on, so every call gates itself here.
 */
final readonly class ConfigProposalTools
{
    private const string PROPOSAL_TYPE = 'subject-update';

    private const string CODE_INVALID_REQUEST = 'invalid_request';

    private const string CODE_INTERNAL_ERROR = 'internal_error';

    private const string CODE_NOT_FOUND = 'not_found';

    private const string CODE_PERMISSION_DENIED = 'permission_denied';

    private const string NOT_AN_OBJECT = 'The configuration must be an object, or a JSON or YAML object string.';

    // parser messages quote the input near the error; a long document must not flood the refusal
    private const int MAX_REASON_LENGTH = 200;

    public function __construct(
        private AgentSessionServiceInterface $sessionService,
        private ProposalWidgetEmitter $widgetEmitter,
        private BoundSessionReferenceResolver $boundSessionReferenceResolver,
        private SecurityServiceInterface $securityService,
        private McpToolErrorHandlerInterface $errorHandler,
        private StoredConfigurationsInterface $stored,
        private AdapterAvailabilityServiceInterface $adapters,
    ) {
    }

    /**
     * The configurations of the policy's kind the current user may read.
     */
    public function list(ConfigProposalPolicyInterface $policy, string $tool): CallToolResult
    {
        $user = $this->allowedUser();
        if ($user === null) {
            return $this->denied();
        }
        if (!$this->adapters->isEnabled($policy->configType())) {
            return $this->disabled($policy);
        }

        try {
            $configurations = [];
            foreach ($this->stored->all() as $configuration) {
                if ($configuration->getType() !== $policy->configType()
                    || !$configuration->isAllowed(PermissionConstants::PLUGIN_DATA_HUB_PERMISSION_READ, $user)) {
                    continue;
                }

                $document = ConfigDocument::readable($configuration->getConfiguration(), $policy);
                $general = $document['general'] ?? [];
                $configurations[] = [
                    'name' => $configuration->getName(),
                    'group' => $general['group'] ?? '',
                    'description' => $general['description'] ?? '',
                    'active' => (bool) ($general['active'] ?? false),
                    ...$policy->summarize($document),
                ];
            }
            $result = $this->successResult(['configurations' => $configurations]);
        } catch (Throwable $e) {
            $result = $this->handledError($e, $tool);
        }

        return $result;
    }

    /**
     * One configuration, as the document a proposal sends back. Withheld paths are left out:
     * handing them to a model would only invite it to send them back.
     */
    public function get(ConfigProposalPolicyInterface $policy, string $tool, string $name): CallToolResult
    {
        $user = $this->allowedUser();
        if ($user === null) {
            return $this->denied();
        }
        if (!$this->adapters->isEnabled($policy->configType())) {
            return $this->disabled($policy);
        }

        try {
            $configuration = $this->load($policy, $name);
            $result = $configuration === null
                || !$configuration->isAllowed(PermissionConstants::PLUGIN_DATA_HUB_PERMISSION_READ, $user)
                ? $this->errorResult(sprintf('No %s named "%s".', $policy->noun(), $name), self::CODE_NOT_FOUND)
                : $this->successResult([
                    'name' => $name,
                    'configuration' => ConfigDocument::readable($configuration->getConfiguration(), $policy),
                    'withheld' => $policy->withheld(),
                ]);
        } catch (Throwable $e) {
            $result = $this->handledError($e, $tool, ['name' => $name]);
        }

        return $result;
    }

    /**
     * Records a configuration — a change to one, or a new one — as a proposal the user reviews,
     * instead of writing it.
     *
     * @param array<string, mixed>|string $configuration
     */
    public function propose(
        ConfigProposalPolicyInterface $policy,
        string $tool,
        string $name,
        array|string $configuration,
        ?string $summary,
    ): CallToolResult {
        $user = $this->allowedUser();
        if ($user === null) {
            return $this->denied();
        }
        if (!$this->adapters->isEnabled($policy->configType())) {
            return $this->disabled($policy);
        }

        try {
            $result = $this->record($policy, $user, $name, $configuration, $summary);
        } catch (Throwable $e) {
            $result = $this->handledError($e, $tool, ['name' => $name]);
        }

        return $result;
    }

    /**
     * @param array<string, mixed>|string $configuration
     */
    private function record(
        ConfigProposalPolicyInterface $policy,
        User $user,
        string $name,
        array|string $configuration,
        ?string $summary,
    ): CallToolResult {
        // the chat's session, or in a configured MCP server the acting user's session on that server
        $sessionId = $this->boundSessionReferenceResolver->resolveProposalContext();
        $existing = $this->load($policy, $name);
        $proposed = $this->decode($configuration);
        // folded only once the sections are known to belong: a refused one never reaches a state
        $state = $proposed === null
            || ConfigDocument::unknownSections($proposed, $policy) !== []
            || ConfigDocument::refusedPaths($proposed, $policy) !== []
            || ConfigDocument::misshapenSections($proposed, $existing?->getConfiguration() ?? []) !== []
            ? null
            : $this->stateFor($policy, $name, $existing, $proposed);

        $undecodable = $proposed === null && !is_array($configuration) ? $this->whyUndecodable($configuration) : null;
        $problem = $this->problemWith($policy, $user, $sessionId, $name, $existing, $proposed, $state, $undecodable);
        if ($problem !== null || $sessionId === null || $state === null) {
            return $this->errorResult($problem ?? 'No chat session context.');
        }

        if ($existing === null) {
            // a configuration nobody switched on must not go live because it was reviewed
            $state['general']['active'] ??= false;
            $state['general']['path'] ??= '';
            $state[ConfigDocument::CREATE_MARKER] = true;
        }

        $proposalId = bin2hex(random_bytes(16));
        $label = $existing === null
            ? sprintf('A new %s %s', $name, $policy->noun())
            : sprintf('Proposed changes to the %s %s', $name, $policy->noun());

        $this->sessionService->setProposalData($sessionId, $proposalId, [
            'proposalType' => self::PROPOSAL_TYPE,
            'subjectType' => $policy->subjectType(),
            'subjectRef' => $name,
            'subjectState' => $state,
            'label' => $label,
            // the card and the review title say "new" rather than "changed" on this
            'isNew' => $existing === null,
        ], (int) $user->getId());

        $result = ['proposalId' => $proposalId, 'name' => $name];
        $result += $this->widgetEmitter->buildAutoEmit(
            self::PROPOSAL_TYPE,
            [$proposalId],
            $summary ?? $label,
            null,
            $sessionId,
        );

        return $this->successResult($result);
    }

    /**
     * The stored document with the proposal folded in, under the subject's own identity. A name
     * nothing is stored under creates, so there the proposal is the whole configuration.
     *
     * @param array<string, mixed> $proposed
     *
     * @return array<string, mixed>
     */
    private function stateFor(
        ConfigProposalPolicyInterface $policy,
        string $name,
        ?Configuration $existing,
        array $proposed,
    ): array {
        $stored = ConfigDocument::readable($existing?->getConfiguration() ?? [], $policy);
        $state = ConfigDocument::fold($stored, $proposed, $policy);

        // the subject strips these from its own state; proposing them back adds leaves to the
        // review that name a change nobody made
        foreach (ConfigDocument::VOLATILE_GENERAL as $volatile) {
            unset($state['general'][$volatile]);
        }

        // identity and adapter type belong to the subject, never to a proposal
        $state['general']['name'] = $name;
        $state['general']['type'] = $existing?->getType() ?? $policy->configType();

        // the subject reads its base in this form, so the proposal is compared in it too
        return $policy instanceof ConfigStateNormalizerInterface ? $policy->comparable($state) : $state;
    }

    /**
     * The first reason this proposal cannot be recorded, in the order the agent should fix them.
     *
     * @param array<string, mixed>|null $proposed
     * @param array<string, mixed>|null $state
     */
    private function problemWith(
        ConfigProposalPolicyInterface $policy,
        User $user,
        ?string $sessionId,
        string $name,
        ?Configuration $existing,
        ?array $proposed,
        ?array $state,
        ?string $undecodable,
    ): ?string {
        $checks = [
            fn (): ?string => $sessionId === null ? 'No chat session context.' : null,
            fn (): ?string => $this->identityProblem($policy, $user, $name, $existing),
            fn (): ?string => $proposed === null
                ? self::NOT_AN_OBJECT . ($undecodable === null ? '' : ' ' . $undecodable)
                : null,
            fn (): ?string => self::listed(
                ConfigDocument::unknownSections($proposed ?? [], $policy),
                '%s is not part of a ' . $policy->noun() . '. Read the current document with '
                . $policy->readToolName() . ' and send that back with your changes applied, rather '
                . 'than writing one from memory.',
            ),
            fn (): ?string => self::listed(
                ConfigDocument::refusedPaths($proposed ?? [], $policy),
                '%s cannot be proposed. ' . $policy->withheldReason() . ' Send the document back '
                . 'without them.',
            ),
            fn (): ?string => self::listed(
                ConfigDocument::misshapenSections($proposed ?? [], $existing?->getConfiguration() ?? []),
                '%s must be an object of the keys you change, e.g. {"general": {"description": "..."}}. '
                . 'Omit a section to leave it as it is.',
            ),
            fn (): ?string => self::listed(
                $state === null ? [] : array_values(array_unique([
                    ...ConfigDocument::activeProblems($state, $existing?->getConfiguration() ?? []),
                    ...$policy->problems($state, $existing === null),
                ])),
                '%s',
                "\n",
            ),
            fn (): ?string => $this->unchangedProblem($policy, $name, $existing, $state),
        ];

        foreach ($checks as $check) {
            $problem = $check();
            if ($problem !== null) {
                return $problem;
            }
        }

        return null;
    }

    /**
     * A configuration the user may not open is one they may not propose onto either; a new one
     * needs a name the Data Hub accepts.
     */
    private function identityProblem(
        ConfigProposalPolicyInterface $policy,
        User $user,
        string $name,
        ?Configuration $existing,
    ): ?string {
        if ($existing !== null) {
            return $existing->isAllowed(PermissionConstants::PLUGIN_DATA_HUB_PERMISSION_READ, $user)
                ? null
                : sprintf('No %s named "%s".', $policy->noun(), $name);
        }

        if (!ConfigDocument::isValidName($name)) {
            return sprintf(
                '"%s" cannot name a configuration: use letters, digits, "-" and "_", starting with a '
                . 'letter or digit, and at most %d characters.',
                $name,
                Configuration::MAX_NAME_LENGTH,
            );
        }

        // names are unique across adapters, so another adapter's configuration blocks a create
        if ($this->stored->find($name) !== null) {
            return sprintf('The name "%s" is taken by another Data Hub configuration: choose another name.', $name);
        }

        return $this->mayCreate($policy, $user)
            ? null
            : sprintf('Missing permission to create a %s.', $policy->noun());
    }

    /** the Data Hub's own create permission: an agent proposes no create its user could not make by hand */
    private function mayCreate(ConfigProposalPolicyInterface $policy, User $user): bool
    {
        return $user->isAllowed(PermissionConstants::PLUGIN_DATA_HUB_ADMIN)
            || $user->isAllowed(PermissionConstants::PLUGIN_DATA_HUB_ADAPTER_PREFIX . $policy->configType());
    }

    /**
     * A proposal that changes nothing would put an empty review in front of the user.
     *
     * @param array<string, mixed>|null $state
     */
    private function unchangedProblem(
        ConfigProposalPolicyInterface $policy,
        string $name,
        ?Configuration $existing,
        ?array $state,
    ): ?string {
        if ($existing === null
            || $state === null
            || ConfigDocument::normalized($state)
                !== ConfigDocument::normalized($this->stateFor($policy, $name, $existing, []))) {
            return null;
        }

        return sprintf(
            'This leaves the %s "%s" exactly as it is, so there is nothing to review. Change '
            . 'something, or tell the user that nothing needs changing.',
            $policy->noun(),
            $name,
        );
    }

    /**
     * @param list<string> $items
     */
    private static function listed(array $items, string $message, string $glue = ', '): ?string
    {
        return $items === [] ? null : sprintf($message, implode($glue, $items));
    }

    /**
     * @param array<string, mixed>|string $configuration
     *
     * @return array<string, mixed>|null
     */
    private function decode(array|string $configuration): ?array
    {
        if (is_array($configuration)) {
            return self::objectOrNull($configuration);
        }

        $decoded = json_decode($configuration, true);
        if (!is_array($decoded)) {
            try {
                $decoded = Yaml::parse($configuration);
            } catch (Throwable) {
                $decoded = null;
            }
        }

        return is_array($decoded) ? self::objectOrNull($decoded) : null;
    }

    /**
     * A list's indexes would otherwise be reported as unknown sections; [] stays, it is {} decoded.
     *
     * @param array<mixed> $decoded
     *
     * @return array<string, mixed>|null
     */
    private static function objectOrNull(array $decoded): ?array
    {
        return $decoded !== [] && array_is_list($decoded) ? null : $decoded;
    }

    /**
     * Why decode() found no object in the string, so an agent can repair it instead of retrying blindly.
     */
    private function whyUndecodable(string $configuration): ?string
    {
        $reasons = [];
        $trimmed = trim($configuration);
        $looksLikeJson = $trimmed !== '' && in_array($trimmed[0], ['{', '['], true);
        if ($looksLikeJson) {
            json_decode($configuration, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $reasons[] = 'JSON: ' . self::shortened(json_last_error_msg());
            }
        }

        try {
            $parsed = Yaml::parse($configuration);
            if (!is_array($parsed)) {
                $reasons[] = $parsed === null
                    ? 'It parsed to an empty document, not to an object'
                    : sprintf('It parsed to a scalar (%s), not to an object', get_debug_type($parsed));
            }
        } catch (ParseException $e) {
            $reasons[] = 'YAML: ' . self::shortened($e->getMessage());
        }

        return $reasons === [] ? null : implode('; ', $reasons) . '.';
    }

    private static function shortened(string $message): string
    {
        $message = rtrim(trim($message), '.');
        if (mb_strlen($message) <= self::MAX_REASON_LENGTH) {
            return $message;
        }

        return mb_substr($message, 0, self::MAX_REASON_LENGTH) . '…';
    }

    private function load(ConfigProposalPolicyInterface $policy, string $name): ?Configuration
    {
        $configuration = $this->stored->find($name);

        return $configuration?->getType() === $policy->configType() ? $configuration : null;
    }

    /**
     * The current user when they may configure the Data Hub at all. Never throws: an
     * unauthenticated user, an unresolvable one and a failing lookup are all a denial.
     */
    private function allowedUser(): ?User
    {
        try {
            $user = $this->securityService->getCurrentUser();
            $allowed = $user instanceof User && $user->isAllowed(PermissionConstants::PLUGIN_DATA_HUB_CONFIG);
        } catch (Throwable) {
            return null;
        }

        return $allowed && $user instanceof User ? $user : null;
    }

    /** a disabled adapter type is unavailable to everyone, admins included, as in the Data Hub */
    private function disabled(ConfigProposalPolicyInterface $policy): CallToolResult
    {
        return $this->errorResult(
            sprintf('The %s adapter is not enabled on this installation.', $policy->configType()),
            self::CODE_NOT_FOUND
        );
    }

    private function denied(): CallToolResult
    {
        return $this->errorResult(
            sprintf('Missing permission %s', PermissionConstants::PLUGIN_DATA_HUB_CONFIG),
            self::CODE_PERMISSION_DENIED
        );
    }

    /**
     * The handler decides disclosure, this decides presentation — only an argument error comes
     * back verbatim, everything else becomes a generic sentence plus a correlation id.
     *
     * @param array<string, mixed> $context
     */
    private function handledError(Throwable $exception, string $tool, array $context = []): CallToolResult
    {
        return $this->errorResult(
            $this->errorHandler->handle($exception, $tool, $context),
            $exception instanceof InvalidMcpToolArgumentException
                ? self::CODE_INVALID_REQUEST
                : self::CODE_INTERNAL_ERROR,
        );
    }

    private function errorResult(string $message, string $code = self::CODE_INVALID_REQUEST): CallToolResult
    {
        return new CallToolResult(
            [new TextContent($this->encode(['error' => $message, 'code' => $code]))],
            isError: true
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function successResult(array $payload): CallToolResult
    {
        return new CallToolResult([new TextContent($this->encode($payload))], isError: false);
    }

    /**
     * Compact on purpose: the payload is read by a model. JSON_INVALID_UTF8_SUBSTITUTE keeps a
     * label with invalid UTF-8 from collapsing the envelope to an empty result that reads as
     * success.
     *
     * @param array<string, mixed> $payload
     */
    private function encode(array $payload): string
    {
        return (string) json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
