/*
  ProcessProduction (FCL-WMS10): leave dispatch transfers that belong to a combined production order.

  A combined order (stuffing -> packing as one order) sends its own production order to BC. Its transfer to dispatch is
  still an idt_transfers line, so without this change step 7 (Packing) would build a P20/P21/P22 order from it as well,
  and steps 9-11 (Stuffing, Cont-Smoking, Filling) would build theirs from that one: BC would get every batch twice.

  Only step 7 changes: it skips a transfer listed in combined_order_weighings. Every other transfer is handled as before,
  so the script can run before combined orders are switched on. It edits the step as it is on the server (it does not
  replace the text), changes nothing if the text is not what is expected, and can be run again safely.

  Deploy as sysadmin on FCL-WMS10, AFTER the WMS migration 2026_11_30_090000 (it creates the table; the step would fail
  without it) and BEFORE setting COMBINED_ORDERS=true.
  Roll back: run the block at the end.
*/
USE [msdb];
SET NOCOUNT ON;

IF OBJECT_ID(N'calibra.dbo.combined_order_weighings') IS NULL
BEGIN
    RAISERROR(N'Run the WMS migration 2026_11_30_090000_create_combined_orders first. Nothing was changed.', 16, 1);
    RETURN;
END

DECLARE @command nvarchar(max), @step int,
        @anchor nvarchar(100) = N'AND o.receiver_total_weight > 0',
        @skip nvarchar(500) = N' /* combined-orders */ AND NOT EXISTS (SELECT 1 FROM [calibra].[dbo].[combined_order_weighings] cw WHERE cw.idt_transfer_id = o.id) /* end combined-orders */';

SELECT @command = s.command, @step = s.step_id
FROM dbo.sysjobs j JOIN dbo.sysjobsteps s ON s.job_id = j.job_id
WHERE j.name = N'ProcessProduction' AND s.step_name = N'Packing';

IF @command IS NULL
    RAISERROR(N'Step Packing of job ProcessProduction was not found. Nothing was changed.', 16, 1);
ELSE IF CHARINDEX(N'/* combined-orders */', @command) > 0
    PRINT 'Already applied. Nothing was changed.';
ELSE IF (LEN(@command) - LEN(REPLACE(@command, @anchor, N''))) / LEN(@anchor) <> 1
    RAISERROR(N'The Packing step is not as expected (the line "%s" must be there once). Nothing was changed.', 16, 1, @anchor);
ELSE
BEGIN
    SET @command = REPLACE(@command, @anchor, @anchor + @skip);
    EXEC dbo.sp_update_jobstep @job_name = N'ProcessProduction', @step_id = @step, @command = @command;
    PRINT 'Applied: the Packing step skips transfers of combined orders.';
END
GO

/* Roll back (switch COMBINED_ORDERS off first):

USE [msdb];
DECLARE @command nvarchar(max), @step int,
        @skip nvarchar(500) = N' /* combined-orders */ AND NOT EXISTS (SELECT 1 FROM [calibra].[dbo].[combined_order_weighings] cw WHERE cw.idt_transfer_id = o.id) /* end combined-orders */';
SELECT @command = REPLACE(s.command, @skip, N''), @step = s.step_id
FROM dbo.sysjobs j JOIN dbo.sysjobsteps s ON s.job_id = j.job_id
WHERE j.name = N'ProcessProduction' AND s.step_name = N'Packing';
EXEC dbo.sp_update_jobstep @job_name = N'ProcessProduction', @step_id = @step, @command = @command;

*/
