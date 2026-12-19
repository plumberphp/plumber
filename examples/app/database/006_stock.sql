-- Stock reservation (App\Stock\OrderStock). Plain SQL that SQLite, PostgreSQL and MySQL 8.0.16+ all accept.
CREATE TABLE orders (
    id INTEGER PRIMARY KEY,
    status VARCHAR(10) NOT NULL DEFAULT 'pending'
        CHECK (status IN ('pending', 'reserved', 'paid', 'released')),
    reserved_until TIMESTAMP NULL
);

CREATE INDEX orders_expiry ON orders (status, reserved_until);

CREATE TABLE products (
    id INTEGER PRIMARY KEY,
    stock INTEGER NOT NULL CHECK (stock >= 0)
);

CREATE TABLE order_lines (
    order_id INTEGER NOT NULL,
    product_id INTEGER NOT NULL,
    quantity INTEGER NOT NULL CHECK (quantity > 0),
    PRIMARY KEY (order_id, product_id),
    FOREIGN KEY (order_id) REFERENCES orders (id),
    FOREIGN KEY (product_id) REFERENCES products (id)
);
