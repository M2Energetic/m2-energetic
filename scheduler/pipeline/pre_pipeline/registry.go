package prepipeline

import (
	"context"
	"database/sql"

	"github.com/PCODE-pl/M2Energetic/scheduler/pipeline/model"
)

type PrepareQueryFunc func(*model.QueryData) error

type Handler func(
	ctx context.Context,
	db *sql.DB,
	blueprint model.PipelineBlueprint,
	tasksChan chan<- *model.QueryData,
	prepareQuery PrepareQueryFunc,
) (int, error)

var handlers []Handler

func Register(handler Handler) {
	handlers = append(handlers, handler)
}

func Run(
	ctx context.Context,
	db *sql.DB,
	blueprint model.PipelineBlueprint,
	tasksChan chan<- *model.QueryData,
	prepareQuery PrepareQueryFunc,
) (int, error) {
	enqueued := 0
	for _, handler := range handlers {
		handlerEnqueued, err := handler(ctx, db, blueprint, tasksChan, prepareQuery)
		if err != nil {
			return enqueued, err
		}
		enqueued += handlerEnqueued
	}

	return enqueued, nil
}
