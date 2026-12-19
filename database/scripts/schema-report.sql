/*
  READ-ONLY database structure report (SQL Server 2008 R2 or later).

  Lists the structure of the database you run it in: tables, columns, indexes,
  foreign keys, views/procedures/triggers (names only), row counts and which
  migrations are recorded. It only reads the system catalog and the migrations
  table: it changes nothing and prints none of your business data.

  In SQL Server Management Studio:
    1. Open this file and pick the app's database (not master) in the toolbar.
    2. Press F5. One result column appears.
    3. Right-click the result > Save Results As... > calibra-live.csv

  Or from a command prompt (Windows login; for a SQL login use -U name instead of -E):
    sqlcmd -S SERVER -d DATABASE -E -i schema-report.sql -o calibra-live.txt -W -h -1 -w 8000
*/
SET QUOTED_IDENTIFIER ON;                           -- sqlcmd turns this off; the index list needs it
SET ANSI_NULLS ON;
SET NOCOUNT ON;
SET LOCK_TIMEOUT 5000;                              -- give up rather than wait on a busy table
SET TRANSACTION ISOLATION LEVEL READ UNCOMMITTED;   -- take no locks that could block the app

DECLARE @sql nvarchar(max);

SET @sql = N'
SELECT line FROM (
    SELECT 0 AS part, CAST(N''DB '' + DB_NAME() + N'' version='' + CAST(SERVERPROPERTY(''ProductVersion'') AS nvarchar(50))
        + N'' compatibility='' + CAST(d.compatibility_level AS nvarchar(10)) + N'' collation='' + ISNULL(d.collation_name, N'''') AS nvarchar(4000)) AS line
    FROM sys.databases d WHERE d.database_id = DB_ID()

    UNION ALL
    SELECT 1, N''COL '' + t.name + N''.'' + c.name + N'' '' + ty.name + N''('' + CAST(c.max_length AS nvarchar(10)) + N'','' + CAST(c.precision AS nvarchar(10))
        + N'','' + CAST(c.scale AS nvarchar(10)) + N'') '' + CASE WHEN c.is_nullable = 1 THEN N''null'' ELSE N''notnull'' END
        + CASE WHEN c.is_computed = 1 THEN N'' computed'' ELSE N'''' END + N'' def='' + ISNULL(CAST(dc.definition AS nvarchar(1000)), N'''')
    FROM sys.tables t
    JOIN sys.columns c ON c.object_id = t.object_id
    JOIN sys.types ty ON ty.user_type_id = c.user_type_id
    LEFT JOIN sys.default_constraints dc ON dc.object_id = c.default_object_id

    UNION ALL
    SELECT 2, N''IDX '' + t.name + N'' ['' + STUFF((
            SELECT N'','' + c.name
            FROM sys.index_columns ic
            JOIN sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
            WHERE ic.object_id = i.object_id AND ic.index_id = i.index_id
            ORDER BY ic.key_ordinal, ic.index_column_id
            FOR XML PATH(''''), TYPE).value(''.'', ''nvarchar(2000)''), 1, 1, N'''') + N'']''
        + CASE WHEN i.is_unique = 1 THEN N'' unique'' ELSE N'''' END + CASE WHEN i.is_primary_key = 1 THEN N'' pk'' ELSE N'''' END
    FROM sys.indexes i
    JOIN sys.tables t ON t.object_id = i.object_id
    WHERE i.index_id > 0

    UNION ALL
    SELECT 3, N''FK '' + OBJECT_NAME(f.parent_object_id) + N'' -> '' + OBJECT_NAME(f.referenced_object_id) + N'' '' + f.name
    FROM sys.foreign_keys f

    UNION ALL
    SELECT 4, N''OBJ '' + o.name + N'' '' + o.type_desc
    FROM sys.objects o WHERE o.type IN (''V'', ''P'', ''TR'', ''FN'', ''TF'', ''IF'') AND o.is_ms_shipped = 0

    UNION ALL
    SELECT 5, N''ROWS '' + t.name + N'' '' + CAST(SUM(p.rows) AS nvarchar(20))
    FROM sys.tables t
    JOIN sys.partitions p ON p.object_id = t.object_id AND p.index_id IN (0, 1)
    GROUP BY t.name';

-- Only when the app's migrations table exists.
IF OBJECT_ID(N'dbo.migrations', N'U') IS NOT NULL
    SET @sql = @sql + N'
    UNION ALL
    SELECT 6, N''MIG '' + CAST(m.batch AS nvarchar(10)) + N'' '' + m.migration COLLATE DATABASE_DEFAULT
    FROM dbo.migrations m';

SET @sql = @sql + N'
) report
ORDER BY part, line;';

EXEC sp_executesql @sql;
