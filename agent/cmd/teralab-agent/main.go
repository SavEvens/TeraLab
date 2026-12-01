// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package main

import (
	"context"
	"fmt"
	"log/slog"
	"os"
	"os/signal"
	"syscall"

	"github.com/SavEvens/TeraLab/agent/internal/agent"
	"github.com/SavEvens/TeraLab/agent/internal/capture"
	"github.com/SavEvens/TeraLab/agent/internal/config"
)

func main() {
	// Hidden exec wrapper: apply the bounded rlimits and no_new_privileges the
	// capture manager requested, then replace this process with the configured
	// capture program. Never exposed as an agent RPC.
	if len(os.Args) > 1 && os.Args[1] == capture.ExecSubcommand {
		if err := capture.RunExec(os.Args[2:]); err != nil {
			fmt.Fprintln(os.Stderr, "capture exec failed")
			os.Exit(1)
		}
		return
	}

	logger := slog.New(slog.NewTextHandler(os.Stderr, &slog.HandlerOptions{Level: slog.LevelInfo}))
	cfg, err := config.Load()
	if err != nil {
		logger.Error("configuration failed", "error", err)
		os.Exit(1)
	}

	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGINT, syscall.SIGTERM)
	defer stop()

	if err := agent.New(cfg, logger).Run(ctx); err != nil {
		logger.Error("agent stopped", "error", err)
		os.Exit(1)
	}
}
