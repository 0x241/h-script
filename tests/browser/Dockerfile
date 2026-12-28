FROM mcr.microsoft.com/playwright:v1.63.0-noble@sha256:eff16c30e6f3f4af0a03fa4b706120d5e9b0891c344a27d64559aff5900a4a27
WORKDIR /tests
COPY package.json package-lock.json ./
RUN npm ci --ignore-scripts --no-audit --no-fund
COPY playwright.config.cjs release.spec.cjs image-security.spec.cjs image-fixture.cjs csp.config.cjs csp.spec.cjs security-phase4.config.cjs security-phase4.spec.cjs run.sh ./
# Negative control for tests/browser_fixture_permissions.sh. docker cp may
# change the owner to the container user even when archive mode is requested.
RUN install -m 0600 -o 0 -g 0 /dev/null /tmp/root-owned.txt
USER pwuser
CMD ["sh", "run.sh"]
