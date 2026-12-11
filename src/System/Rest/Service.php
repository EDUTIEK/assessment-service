<?php

declare(strict_types=1);

namespace Edutiek\AssessmentService\System\Rest;

use Edutiek\AssessmentService\System\Data\TokenRepo;
use Edutiek\AssessmentService\System\Config\ReadService as ConfigReadService;
use Edutiek\AssessmentService\System\User\ReadService as UserReadService;
use Edutiek\AssessmentService\System\Language\ReadService as Language;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\ResponseInterface as Response;
use Edutiek\AssessmentService\System\Data\Token;
use Fig\Http\Message\StatusCodeInterface;
use DateTimeImmutable;
use DateTimeInterface;

class Service implements RestHelper
{
    private ?Token $token = null;
    private $token_found = false;

    public function __construct(
        private readonly TokenRepo $repo,
        private readonly ConfigReadService $config,
        private readonly UserReadService $users,
        private readonly Language $lang,
        private readonly RestContext $context
    ) {
    }

    public function createToken(int $user_id): Token
    {
        $this->repo->deleteByUserId($user_id);
        $this->token = $this->repo->new($user_id, $this->config->getSetup()->getSessionExpire());
        return $this->token;
    }

    public function getToken(): ?Token
    {
        return $this->token;
    }

    public function getTokenFound(): bool
    {
        return $this->token_found;
    }

    public function deleteToken(): void
    {
        if ($this->token !== null) {
            $this->repo->delete($this->token->getId());
        }
        $this->token = null;
    }

    public function init(): void
    {
        $this->context->initCall();

        if ($this->context->getRequestMethod() === 'OPTIONS') {
            $this->context->sendResponse(StatusCodeInterface::STATUS_OK, '', $this->getCommonHeaders());
        }
    }

    public function authenticate(): int
    {
        // check this before token is loaded, to prevent token being renewed when response is sent
        if ($this->config->getConfig()->getSimulateOffline()) {
            throw new RestException($this->lang->txt('rest_offline_mode'), RestException::SERVICE_UNAVAILABLE);
        }

        $auth = $this->context->getHeaders()['Authorization'] ?? [];
        if (count($auth) == 1 && preg_match('/Bearer\s(\S+)/', reset($auth), $matches)) {
            $this->token = $this->repo->oneByToken($matches[1]);
        } else {
            throw new RestException($this->lang->txt('rest_invalid_header'), RestException::UNAUTHORIZED);
        }

        if ($this->token === null) {
            throw new RestException($this->lang->txt('rest_token_not_found'), RestException::UNAUTHORIZED);
        }

        // this is used to distinct an expired token from a token that was changed by a different client
        $this->token_found = true;

        if (!$this->token->isValid()) {
            // prevent token being renewed when response is sent
            $this->token = null;
            throw new RestException($this->lang->txt('rest_token_invalid'), RestException::UNAUTHORIZED);
        }
        if ($this->users->getLoginByUserId($this->token->getUserId()) == '') {
            // prevent token being renewed when response is sent
            $this->token = null;
            throw new RestException($this->lang->txt('rest_user_not_found'), RestException::NOT_FOUND);
        }

        $this->context->initUser($this->token->getUserId());
        $this->context->setAlive($this->token->getUserId());

        return $this->token->getUserId();
    }

    public function getRoute(): string
    {
        return $this->context->getRoute();
    }

    public function getParams(): array
    {
        return $this->context->getParams();
    }

    public function getJsonData(Request $request): array
    {
        $contentType = $request->getHeaderLine('Content-Type');
        if (strstr($contentType, 'application/json')) {
            $contents = json_decode(file_get_contents('php://input'), true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return (array) $contents;
            }
        }
        return [];
    }

    public function setJsonResponse(Response $response, int $status, $data = []): Response
    {
        $this->updateToken();
        foreach ($this->getCommonHeaders() as $name => $value) {
            $response = $response->withHeader($name, $value);
        }
        $response = $response->withStatus($status);
        $response->getBody()->write(json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE));
        return $response;
    }

    public function sendPlainResponse(int $status_code, string $body = ''): never
    {
        $this->updateToken();
        $this->context->sendResponse($status_code, $body, $this->getCommonHeaders());
    }

    /**
     * Update the token that is resend to the app
     * - must be done before getCommonHeaders() when a response is sent from this service
     * - must not be done when a response is sent without getCommonHeaders(), e.g. files
     */
    private function updateToken()
    {
        if ($this->token) {
            $expire = $this->config->getSetup()->getSessionExpire();
            if ($this->token->shouldRenew($expire)) {
                $this->token->renew($expire);
            } else {
                $this->token->refresh($expire);
            }
            $this->repo->save($this->token);
        }
    }


    private function getCommonHeaders(): array
    {
        // todo: distinct 'Access-Control-Allow-Origin' between local development and production
        return [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Allow-Headers' => 'Authorization, Content-Type',
        'Access-Control-Allow-Methods' => 'GET, POST, PUT, DELETE, OPTIONS',
        'Access-Control-Expose-Headers' => 'X-Access-Token, X-Server-Time',
        'X-Access-Token' => $this->token?->getToken() ?? '',
        'X-Server-Time' => (string) time(),
        ];
    }
}
