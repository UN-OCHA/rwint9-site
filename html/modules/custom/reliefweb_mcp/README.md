# ReliefWeb MCP server

## Todo

### html/modules/custom/reliefweb_mcp/src/Middleware/ToolScopeMiddleware.php

Comment on lines +88 to +91

```php
    $contents = $this->readBoundedBody($body, StreamableHttpTransport::DEFAULT_MAX_BODY_BYTES);
    if ($body->isSeekable()) {
      $body->rewind();
    }
```

Preserve request bodies when delegating fallback requests
The fallback consumes non-seekable request streams but delegates the unchanged request. When no parsed JSON body is available, an otherwise valid request reaches the SDK at EOF and fails parsing; an oversized unknown-length stream can likewise lose the intended 413 response. Buffer into a replacement seekable stream before delegation, and handle oversized bodies without passing a partially consumed stream downstream.

### html/modules/custom/reliefweb_mcp/src/Plugin/mcp_server/Tool/OrganizationTool.php

```php
    $data = [];

    if (!empty($result)) {
      $terms = $this->entityTypeManager->getStorage('taxonomy_term')->loadMultiple($result);
```

Bound organization search results before loading entities
Every organization search loads and access-checks all partial matches before slicing, even with limit: 0 or the default limit of 10. A common one-letter search consequently hydrates potentially thousands of entities on this anonymously accessible endpoint. Preserve exact-match ordering, but use bounded exact/non-exact queries or database-side ranking so pagination limits the entities loaded; short-circuit zero-limit requests.
