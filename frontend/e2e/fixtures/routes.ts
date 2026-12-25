// The route lists live under src/ so nothing in src/ imports a folder the Docker image leaves out (.dockerignore: frontend/e2e).
export * from '../../src/test/routeInventory'
