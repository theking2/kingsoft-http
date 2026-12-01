<?php declare(strict_types=1);
namespace Kingsoft\Http;

interface RestInterface
{
  public function get(): void;
  public function post(): void;
  public function put(): void;
  public function delete(): void;
  public function head(): void;
  public function options(): void;
  public function handleRequest(): void;
  /**
   * Max age in seconds for caching the preflight (OPTIONS) response,
   * sent as Access-Control-Max-Age. null means the header is not sent.
   */
  public function getMaxAge(): ?int;
}
