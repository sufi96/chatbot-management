-- Runs once, when the PostgreSQL container first creates its data directory.
--
-- The schema is not here. Laravel's migrations own it (php artisan migrate
-- --seed), and the engine reads what they made. This file only enables
-- pgvector, which needs a superuser that the application's user may not be.
CREATE EXTENSION IF NOT EXISTS vector;
