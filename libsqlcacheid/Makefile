CC ?= cc
CFLAGS ?= -O3 -std=c99 -Wall -Wextra -Wpedantic -fPIC
LDFLAGS ?= -shared
TARGET ?= libsqlcacheid.so

.PHONY: all clean test

all: $(TARGET)

$(TARGET): sqlcacheid.c sqlcacheid.h
	$(CC) $(CFLAGS) $(LDFLAGS) -o $(TARGET) sqlcacheid.c

test: $(TARGET)
	php test.php

clean:
	rm -f $(TARGET)
