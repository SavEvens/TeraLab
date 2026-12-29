// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

// Command teralab-capture-helper is an ordinary unprivileged per-user desktop
// application. It exposes a fixed numeric loopback API and launches the user's
// own Wireshark; it is not a service, browser extension, or privileged helper.
package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"log/slog"
	"net"
	"net/http"
	"os"
	"os/signal"
	"syscall"

	"github.com/SavEvens/TeraLab/helper/internal/config"
	"github.com/SavEvens/TeraLab/helper/internal/discovery"
	"github.com/SavEvens/TeraLab/helper/internal/exchange"
	"github.com/SavEvens/TeraLab/helper/internal/launcher"
	"github.com/SavEvens/TeraLab/helper/internal/localapi"
	"github.com/SavEvens/TeraLab/helper/internal/relay"
)

func main() {
	if err := run(); err != nil {
		fmt.Fprintln(os.Stderr, "teralab-capture-helper:", err)
		os.Exit(1)
	}
}

func run() error {
	configPath := flag.String("config", os.Getenv("TERALAB_CAPTURE_HELPER_CONFIG"),
		"path to the per-user helper settings JSON file")
	flag.Parse()

	settings, err := config.Load(*configPath)
	if err != nil {
		return err
	}
	logger := slog.New(slog.NewTextHandler(os.Stderr, &slog.HandlerOptions{Level: slog.LevelInfo}))

	lifecycle, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()

	finder := discovery.New(discovery.Config{Override: settings.WiresharkPath})
	client := exchange.NewClient(exchange.NewHTTPClient(), settings.Origins)
	client.StreamHTTP = exchange.NewStreamHTTPClient()
	relayService := relay.New(relay.Config{AcceptTimeout: settings.AcceptTimeout})
	launchService := launcher.New(launcher.Config{
		Discovery: finder,
		Exchange:  client,
		Relay:     relayService,
		Logger:    logger,
	})
	api, err := localapi.New(localapi.Config{
		Origins:      settings.Origins,
		Discovery:    finder,
		Launcher:     launchService,
		Lifecycle:    lifecycle,
		HandshakeTTL: settings.HandshakeTTL,
		MaxBodyBytes: settings.MaxBodyBytes,
		RateFailures: settings.RateFailures,
		RateWindow:   settings.RateWindow,
		Logger:       logger,
	})
	if err != nil {
		return err
	}
	listener, err := net.Listen("tcp", settings.BindAddress)
	if err != nil {
		return fmt.Errorf("helper API port is unavailable: %w", err)
	}
	go func() {
		<-lifecycle.Done()
		_ = api.Close()
	}()
	logger.Info("capture helper listening", "address", settings.BindAddress)
	if err := api.Serve(listener); err != nil && !errors.Is(err, http.ErrServerClosed) {
		return err
	}
	return nil
}
