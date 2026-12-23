//go:build !unix

package modules

import (
	"os"
	"os/exec"
	"syscall"
)

// ownGroup leaves the command as it is: process groups are Unix's.
func ownGroup(*exec.Cmd) {}

// signalAll sends the signal to a command that was started; a kill where
// there is no other signal.
func signalAll(cmd *exec.Cmd, signal syscall.Signal) {
	if signal == syscall.SIGKILL || cmd.Process.Signal(signal) != nil {
		_ = cmd.Process.Signal(os.Kill)
	}
}

// killGroup does nothing: process groups are Unix's.
func killGroup(*exec.Cmd) {}
