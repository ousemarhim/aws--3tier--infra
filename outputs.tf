output "alb_dns_name" {
  description = "URL de l'application (ouvrir dans le navigateur)"
  value       = "http://${aws_lb.app.dns_name}"
}

output "rds_endpoint" {
  value = aws_db_instance.main.address
}

output "redis_primary_endpoint" {
  value = aws_elasticache_replication_group.redis.primary_endpoint_address
}

output "efs_id" {
  value = aws_efs_file_system.materials.id
}

output "asg_name" {
  value = aws_autoscaling_group.app.name
}
